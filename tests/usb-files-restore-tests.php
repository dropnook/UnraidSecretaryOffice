<?php
declare(strict_types=1);

/*
 * Mr. Restori reads a USB disk of plain files (agent/desks/restore-files.php, USB piece F4). The disk is a folder that the
 * tests' mount moves to the mount point (with its line in the mounts file, the options as asked); the device links, sysfs,
 * lsblk and devs.ini are the tests' own. No real disk, no Kopia, no Docker.
 */

const UF_ID = '7e57f11e';
const UF_UUID = 'cccc-dddd';

/**
 * A server with one USB disk of plain files: $tmp/disk is the disk (marker: this server's, folder Tower), plugged in.
 * $own: the disk is this server's target (targets.ini); else nobody knows it yet (a foreign server's, `server` its id).
 * Returns {ctx, mounted(), log(), try(), tree(), stop()}.
 */
function ufWorld(string $tmp, bool $own = true): array
{
    foreach (["$tmp/sbin", "$tmp/root", "$tmp/disk/Tower", "$tmp/uuid", "$tmp/state", "$tmp/data/restore", "$tmp/devdisk/by-label", "$tmp/devdisk/by-uuid", "$tmp/sys",
              "$tmp/devices/pci0/usb2/2-1/block/sdx/dev-sdx1", "$tmp/server"] as $d) {
        @mkdir($d, 0700, true);
    }
    // mounted = moved to the mount point, with its line in the mounts file: the options exactly as asked ($tmp/mount-opts: others)
    file_put_contents("$tmp/sbin/mount", "#!/bin/bash\necho \"mount \$4\" >> '$tmp/disk.txt'\n[[ -f '$tmp/mount-fails' ]] && exit 32\nrmdir \"\$6\" && mv '$tmp/disk' \"\$6\" || exit 1\n"
        . "o=\"\$4\"; [[ \",\$o,\" == *,ro,* ]] || o=\"rw,\$o\"; [[ -f '$tmp/mount-opts' ]] && o=\$(cat '$tmp/mount-opts')\necho \"\$5 \$6 xfs \$o 0 0\" >> '$tmp/mounts'\n");
    // $tmp/umount-busy: something outside the office stands on the disk - a plain umount refuses (round 4, review A2), a lazy one detaches
    file_put_contents("$tmp/sbin/umount", "#!/bin/bash\nl=''; [[ \"\$1\" == -l ]] && { l=' -l'; shift; }\n"
        . "[[ -z \"\$l\" && -f '$tmp/umount-busy' ]] && { echo 'umount busy' >> '$tmp/disk.txt'; echo \"umount: \$1: target is busy.\" >&2; exit 32; }\necho \"umount\$l\" >> '$tmp/disk.txt'\n"
        . "grep -v \" \$1 xfs \" '$tmp/mounts' > '$tmp/mounts.new'; mv '$tmp/mounts.new' '$tmp/mounts'\nmv \"\$1\" '$tmp/disk' && mkdir \"\$1\"\n");
    file_put_contents("$tmp/sbin/sync", "#!/bin/bash\necho sync >> '$tmp/disk.txt'\n");
    foreach (['mount', 'umount', 'sync'] as $b) {
        chmod("$tmp/sbin/$b", 0755);
    }
    touch("$tmp/dev-sdx1");
    symlink("$tmp/dev-sdx1", "$tmp/uuid/" . UF_UUID);
    symlink("$tmp/dev-sdx1", "$tmp/devdisk/by-label/USO-7e57");
    symlink("$tmp/dev-sdx1", "$tmp/devdisk/by-uuid/" . UF_UUID);
    symlink("$tmp/devices/pci0/usb2/2-1/block/sdx/dev-sdx1", "$tmp/sys/dev-sdx1");
    file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
    file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
    file_put_contents("$tmp/disks.ini", '');
    file_put_contents("$tmp/devs.ini", "[\"dev1\"]\ndevice=\"sdx\"\nspundown=\"0\"\n");
    file_put_contents("$tmp/server/secret.txt", 'the server\'s own');
    $lsblk = (string) json_encode(['blockdevices' => [['name' => 'sdx', 'path' => '/dev/sdx', 'type' => 'disk', 'tran' => 'usb', 'size' => 4000000000000, 'rm' => false, 'model' => 'Elements',
        'serial' => 'S9', 'children' => [['name' => 'dev-sdx1', 'path' => '/dev/sdx1', 'type' => 'part', 'fstype' => 'xfs', 'label' => 'USO-7e57', 'uuid' => UF_UUID, 'mountpoint' => null]]]]]);
    $ctx = ['root' => "$tmp/root", 'uuid_dir' => "$tmp/uuid", 'mounts' => "$tmp/mounts", 'var_ini' => "$tmp/var.ini", 'state' => "$tmp/state", 'bin' => "$tmp/sbin",
            'dev_disk' => "$tmp/devdisk", 'sys_block' => "$tmp/sys", 'lsblk' => $lsblk, 'disks_ini' => "$tmp/disks.ini", 'devs_ini' => "$tmp/devs.ini", 'markers' => [UF_UUID => "$tmp/disk"]];
    $server = $own ? (string) targetServerId($ctx) : str_repeat('f', 16);
    file_put_contents("$tmp/disk/" . TARGET_MARKER, (string) json_encode(['v' => 1, 'id' => UF_ID, 'mode' => 'files', 'server_id' => $server, 'server_name' => $own ? 'Tower' : 'OldBox',
        'created' => '2026-11-30T10:00', 'folder' => 'Tower', 'disk_id' => str_repeat('a1', 8)]));
    file_put_contents("$tmp/targets.ini", $own ? "[target \"" . UF_ID . "\"]\nkind = usb\nmode = files\nname = USB Wohnzimmer\nfs_uuid = " . UF_UUID . "\nfolder = Tower\nkeep = 7 4 6\n" : '');
    $saved = $GLOBALS['rs'];
    $GLOBALS['rs']['data'] = "$tmp/data/restore";
    $GLOBALS['rs']['job_file'] = "$tmp/data/restore-job.json";
    $GLOBALS['rs']['targets_file'] = "$tmp/targets.ini";
    $GLOBALS['rs']['target_ctx'] = $ctx;
    unset($GLOBALS['rs']['target_open'], $GLOBALS['rs']['target_keep'], $GLOBALS['rs']['files_held'], $GLOBALS['rs']['files_seen'], $GLOBALS['rs']['files_req']);
    return ['ctx' => $ctx, 'server' => $server,
        'mounted' => fn (): ?string => preg_match('#^\S+ ' . preg_quote("$tmp/root/" . UF_ID, '#') . ' xfs (\S+) #m', (string) file_get_contents("$tmp/mounts"), $m) ? $m[1] : null,
        'log' => function () use ($tmp): array {
            $l = @file("$tmp/disk.txt", FILE_IGNORE_NEW_LINES) ?: [];
            @unlink("$tmp/disk.txt");
            return $l;
        },
        'try' => function (callable $f): mixed {
            try {
                return $f();
            } catch (Problem $p) {
                return $p->key;
            } finally {
                rsfReleaseAll();
            }
        },
        // everything below a folder as it is: type, mode, size, time, a link's text - never following a link
        'tree' => fn (string $dir): string => (string) shell_exec('cd ' . escapeshellarg($dir) . ' && find . -printf "%y %m %s %T@ %l %p\\0" 2>&1 | sort -z | md5sum'),
        'stop' => function () use ($tmp, $saved): void {
            rsfReleaseAll();
            $GLOBALS['rs'] = $saved;
            exec('chmod -R u+rwX ' . escapeshellarg($tmp) . ' 2>/dev/null; rm -rf ' . escapeshellarg($tmp));
        }];
}

/** A field of the row of UF_ID in a list of rows (by `id` or `key`) - null as it is; 'none': no such row */
function ufField(array $rows, string $by, string $field): mixed
{
    foreach ($rows as $r) {
        if (($r[$by] ?? null) === UF_ID) {
            return $r[$field] ?? null;
        }
    }
    return 'none';
}

/** A state's record in the engine's shape (backup/lib/files.sh files_commit) */
function ufRecord(string $dir, string $state, int $seq, string $server, array $more = []): array
{
    $kind = RSF_KINDS[explode('/', $dir)[0]];
    $t = (int) strtotime(substr($state, 0, 10) . ' ' . substr($state, 11, 2) . ':' . substr($state, 13, 2));
    return array_replace(['v' => 1, 'state' => $state, 'seq' => $seq, 'unit' => ['kind' => $kind, 'name' => $kind === 'flash' ? 'flash' : explode('/', $dir)[1], 'place' => false],
        'run' => date('Ymd-Hi', $t), 'started' => $t, 'copy_from' => $t, 'finished' => $t + 600, 'source_time' => $t, 'engine' => '2.93', 'base' => null, 'files' => 2, 'bytes' => 2000,
        'parts' => [], 'empty' => [], 'bases' => ['cache'], 'missed' => [], 'hidden' => [], 'clamped' => null, 'vanished' => 0, 'live' => [], 'suspect' => null, 'confirmed' => null,
        'server_id' => $server, 'complete' => true], $more);
}

/** A state on the disk: its dated folder with $files (rel => content) and its record ($record: the text instead - a broken one) */
function ufState(string $root, string $dir, string $state, int $seq, string $server, array $files = [], array $more = [], ?string $record = null): void
{
    $u = "$root/$dir";
    @mkdir("$u/.uso", 0755, true);
    @mkdir("$u/$state", 0755, true);
    foreach ($files as $rel => $content) {
        @mkdir(dirname("$u/$state/$rel"), 0755, true);
        file_put_contents("$u/$state/$rel", $content);
    }
    file_put_contents("$u/.uso/$state.json", $record ?? json_encode(ufRecord($dir, $state, $seq, $server, $more)) . "\n");
}

/**
 * Point 1 of F4: a disk of plain files opened to be read - without Kopia, without a password. The engine's lock shared, a
 * read-only mount with the office's options, the marker the recorded one; asleep or not plugged in is said and nothing is
 * mounted; let go at the end, and kept only by the agent for the next click.
 */
function testUsbFilesRestoreOpen(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufopen-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp);
    try {
        $ctx = $w['ctx'];
        $marker = fn (): string => "$tmp/disk/" . TARGET_MARKER;          // written only while the disk is let go
        $good = (string) file_get_contents($marker());
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $w['server'], ['a.jpg' => 'a']);

        same('usb files open: this server\'s target of plain files is known by its id; a Kopia context for it there is none', ['files', 'Tower', false, 'target_unknown'],
            [rsfCtx(UF_ID)['mode'], rsfCtx(UF_ID)['folder'], rsfCtx(UF_ID)['ro'], $w['try'](fn () => rstCtx(UF_ID))]);
        [$mount, $root] = rsfHold(UF_ID);
        same('usb files open: mounted by the office, read-only, with every option of a target\'s mount - no link on it is followed',
            ["$tmp/root/" . UF_ID, "$tmp/root/" . UF_ID . '/Tower', TARGET_MOUNT_OPTS . ',ro', true], [$mount, $root, $w['mounted'](), str_contains(TARGET_MOUNT_OPTS, 'nosymfollow')]);
        same('usb files open: … and the engine finds its lock held meanwhile (a reader: shared)', [null, true], [targetBusyTake(UF_ID, $ctx), targetBeingRead(UF_ID, $ctx)]);
        rsfHold(UF_ID);
        same('usb files open: opened once for one request, however often it is asked', ['mount ' . TARGET_MOUNT_OPTS . ',ro'], $w['log']());
        rsfReleaseAll();
        same('usb files open: let go at the end - unmounted (never a sync on a read-only mount), the lock free', [null, ['umount'], true],
            [$w['mounted'](), $w['log'](), is_resource($h = targetBusyTake(UF_ID, $ctx)) && (targetBusyFree($h) ?? true)]);

        // the agent keeps it for the next click, and lets it go by its tick
        $GLOBALS['rs']['target_keep'] = RST_KEEP;
        $GLOBALS['rs']['target_backup_runs'] = false;
        rsfHold(UF_ID);
        rsfReleaseAll();
        $kept = $w['mounted']();
        rsfHold(UF_ID);
        rsfReleaseAll();
        $again = $w['log']();
        rstIdleTick(hrtime(true) / 1e9 + RST_KEEP + 1);
        same('usb files open: in the agent kept open for the next click (no second mount), let go by the tick', [TARGET_MOUNT_OPTS . ',ro', ['mount ' . TARGET_MOUNT_OPTS . ',ro'], null],
            [$kept, $again, $w['mounted']()]);
        // ... and at once when he is let go (what other tests of this worker left of his in the tests' data folder lies aside meanwhile: nothing else starts)
        $others = [];
        foreach (letGoDataPaths('restore') as $n => $x) {
            if (rename($x, "$tmp/others-$n")) {
                $others["$tmp/others-$n"] = $x;
            }
        }
        rsfHold(UF_ID);
        rsfReleaseAll();
        $kept = $w['mounted']();
        $w['log']();
        $own = letGoDataPaths('restore');
        $said = $own === [] ? (desks()['restore']['letgo']['clear'])() : [];
        foreach ($others as $from => $x) {
            rename($from, $x);
        }
        same('usb files open: his let-go lets a disk kept for the next click go at once - unmounted, its lock free', [[], TARGET_MOUNT_OPTS . ',ro', [], null, ['umount'], true],
            [$own, $kept, $said, $w['mounted'](), $w['log'](), is_resource($h = targetBusyTake(UF_ID, $ctx)) && (targetBusyFree($h) ?? true)]);
        unset($GLOBALS['rs']['target_keep'], $GLOBALS['rs']['target_backup_runs']);
        $w['log']();

        // not plugged in, asleep: said - and nothing mounted
        unlink("$tmp/uuid/" . UF_UUID);
        same('usb files open: not plugged in - said, nothing mounted', ['restore_files_absent', []], [$w['try'](fn () => rsfHold(UF_ID)), $w['log']()]);
        symlink("$tmp/dev-sdx1", "$tmp/uuid/" . UF_UUID);
        file_put_contents("$tmp/devs.ini", "[\"dev1\"]\ndevice=\"sdx\"\nspundown=\"1\"\n");
        same('usb files open: asleep - said, never woken by a look (no mount)', [true, 'restore_files_asleep', []], [rsfAsleep(UF_UUID, $ctx), $w['try'](fn () => rsfHold(UF_ID)), $w['log']()]);
        same('usb files open: … with the user\'s «wake» it is read', ["$tmp/root/" . UF_ID, ['mount ' . TARGET_MOUNT_OPTS . ',ro', 'umount']], [$w['try'](fn () => rsfHold(UF_ID, true)[0]), $w['log']()]);
        file_put_contents("$tmp/devs.ini", "[\"dev1\"]\ndevice=\"sdx\"\nspundown=\"0\"\n");

        // the engine writes there: never beside it
        $engine = targetBusyTake(UF_ID, $ctx);
        same('usb files open: while a backup writes to the disk - busy, nothing mounted', ['restore_target_busy', []], [$w['try'](fn () => rsfHold(UF_ID)), $w['log']()]);
        targetBusyFree($engine);

        // a mount that is not the office's read-only one with every option: not believed
        file_put_contents("$tmp/mount-opts", 'ro,noatime,nodev,nosuid,noexec');
        same('usb files open: mounted without nosymfollow - not read', 'restore_files_unsafe', $w['try'](fn () => rsfHold(UF_ID)));
        unlink("$tmp/mount-opts");
        $w['log']();

        // the marker: exactly the recorded one - id, mode, folder, server; a plain file of at most 4096 bytes, never a link
        $lies = [
            'another id' => fn (array $m): array => ['id' => '7e57f11f'] + $m,
            'Kopia mode' => fn (array $m): array => ['mode' => 'kopia'] + $m,
            'another folder' => fn (array $m): array => ['folder' => 'Other'] + $m,
            'a folder that is a way out' => fn (array $m): array => ['folder' => '../server'] + $m,
            'no JSON' => fn (array $m): string => '{"v":1,',
            'too big' => fn (array $m): string => (string) json_encode($m + ['pad' => str_repeat('x', 8000)]),
        ];
        $said = [];
        foreach ($lies as $what => $lie) {
            $new = $lie((array) json_decode($good, true));
            file_put_contents($marker(), is_string($new) ? $new : json_encode($new));
            $said[$what] = $w['try'](fn () => rsfHold(UF_ID));
        }
        unlink($marker());
        symlink("$tmp/server/secret.txt", "$tmp/disk/" . TARGET_MARKER);
        $said['a link'] = $w['try'](fn () => rsfHold(UF_ID));
        unlink("$tmp/disk/" . TARGET_MARKER);
        $said['none'] = $w['try'](fn () => rsfHold(UF_ID));
        file_put_contents("$tmp/disk/" . TARGET_MARKER, $good);
        same('usb files open: a marker that lies (id, mode, folder), is no JSON, too big, a link or gone - not read', array_fill_keys(array_keys($said), 'restore_files_marker'), $said);
        same('usb files open: … and the disk is let go each time', null, $w['mounted']());
        // review M1: this server's own disk whose marker names another server (a new USB stick here, or taken over) - read, read-only, as that
        // server's, and said (testUsbFilesRestoreNewStick)
        file_put_contents($marker(), json_encode(['server_id' => str_repeat('e', 16), 'server_name' => 'NewBox'] + (array) json_decode($good, true)));
        $w['log']();
        same('usb files open: … its marker naming another server - read read-only as that one\'s, said', ["$tmp/root/" . UF_ID, ['mount ' . TARGET_MOUNT_OPTS . ',ro', 'umount'], 'NewBox'],
            [$w['try'](fn () => rsfHold(UF_ID)[0]), $w['log'](), $GLOBALS['rs']['files_other'][UF_ID] ?? null]);
        file_put_contents($marker(), $good);

        // the server's folder on it must be a real folder of that disk
        rename("$tmp/disk/Tower", "$tmp/disk/Tower.real");
        symlink("$tmp/server", "$tmp/disk/Tower");
        same('usb files open: the server\'s folder a link out of the disk - not read', 'restore_files_marker', $w['try'](fn () => rsfHold(UF_ID)));
        unlink("$tmp/disk/Tower");
        same('usb files open: the server\'s folder not made yet (a fresh disk) - open, nothing on it', "$tmp/root/" . UF_ID, $w['try'](fn () => rsfHold(UF_ID)[0]));
        rename("$tmp/disk/Tower.real", "$tmp/disk/Tower");

        // on other hardware (the data folder restored there, or a new USB stick): this server's id is another one - the disk is not «ours»: read
        // read-only as the server its marker names, and said (review M1)
        file_put_contents("$tmp/var.ini", "regGUID=\"9999-0000-abcd-0123456789AB\"\n");
        $r = $w['try'](fn () => [rsfHold(UF_ID)[0], $w['mounted']()]);
        same('usb files open: this server\'s id is computed each time - a disk written by other hardware is not read as this server\'s, but read-only as the one its marker names',
            [["$tmp/root/" . UF_ID, TARGET_MOUNT_OPTS . ',ro'], 'Tower'], [$r, $GLOBALS['rs']['files_other'][UF_ID] ?? null]);
        file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");

        // rstState: the row, from state files and links alone
        $w['log']();
        $row = array_values(array_filter(rstState(['enabled' => false], rsEngine([]), [])['rows'], fn ($r) => $r['key'] === UF_ID))[0] ?? [];
        same('usb files open: his page\'s row - plain files, plugged in, not asleep, nothing mounted for it, no Kopia asked', ['files', true, true, false, false, []],
            [$row['mode'] ?? null, $row['own'] ?? null, $row['present'] ?? null, $row['asleep'] ?? null, $row['reading'] ?? null, $w['log']()]);
        same('usb files open: … and with only such disks here nothing is said about a Kopia container', null, rstState(['enabled' => false], rsEngine([]), [])['kopia']);
        same('usb files open: a path on a target\'s disk is another server\'s word (no devices, no set-uid bits, XML and compose files checked)', [true, false, [UF_ID, 'Tower/Shares/Fotos']],
            [rsForeignPath("$tmp/root/" . UF_ID . '/Tower/Shares/Fotos/2026-12-01_0300/a.jpg'), rsForeignPath("$tmp/server/secret.txt"), rsfUnder("$tmp/root/" . UF_ID . '/Tower/Shares/Fotos')]);
    } finally {
        $w['stop']();
    }
}

/**
 * Point 2 of F4: states as moments. What is on a disk is listed from the folders, every record judged like the engine does;
 * a hand-made hostile disk (links out of it, a lying record, a JSON of 100 MB, names with line breaks) is listed as what it
 * is and changes nothing on the server or on itself. The list is known with nothing mounted; a state picked is read again.
 */
function testUsbFilesRestoreStates(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufstates-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp);
    try {
        $ctx = $w['ctx'];
        $me = $w['server'];
        $root = "$tmp/disk/Tower";
        $fotos = "$root/Shares/Fotos";
        ufState($root, 'Shares/Fotos', '2026-12-01_0300', 1, $me, ['a.jpg' => 'a', 'album/b.jpg' => 'b'], ['bytes' => 2]);
        ufState($root, 'Shares/Fotos', '2026-12-09_0300', 9, $me, ['a.jpg' => 'a2', 'album/c.jpg' => 'c'], ['bytes' => 3, 'suspect' => ['why' => ['files'], 'against' => '2026-12-01_0300', 'files' => [2, 1], 'bytes' => [2, 2], 'disks' => []],
            'missed' => [['path' => 'album/b.jpg', 'from' => null], ['path' => 'a.jpg', 'from' => '2026-12-01_0300']], 'live' => ['album']]);
        // … and what a stranger may have put there
        ufState($root, 'Shares/Fotos', '2026-12-02_0300', 2, $me, [], [], '{}');
        $h = fopen("$fotos/.uso/2026-12-02_0300.json", 'w');
        ftruncate($h, 100 << 20);                                       // a record of 100 MB
        fclose($h);
        ufState($root, 'Shares/Fotos', '2026-12-03_0300', 3, $me, [], [], '{"v":1,');
        symlink("$fotos/2026-12-01_0300", "$fotos/2026-12-04_0300");       // a dated «folder» that is a link
        ufState($root, 'Shares/Fotos', '2026-12-05_0300', 5, str_repeat('e', 16));              // another server's record
        ufState($root, 'Shares/Fotos', '2026-12-06_0300', 6, $me, [], ['parts' => ['../../etc']]);
        ufState($root, 'Shares/Fotos', '2026-12-07_0300', 7, $me);
        unlink("$fotos/.uso/2026-12-07_0300.json");
        symlink("$fotos/.uso/2026-12-01_0300.json", "$fotos/.uso/2026-12-07_0300.json");        // a record that is a link
        ufState($root, 'Shares/Fotos', '2026-12-08_0300', 8, $me, [], ['unit' => ['kind' => 'share', 'name' => 'Other', 'place' => false]]);
        ufState($root, 'Shares/Fotos', '2026-12-10_0300', 10, $me, [], ['missed' => [['path' => '/etc/passwd', 'from' => null]]]);
        ufState($root, 'Shares/Fotos', '2026-12-11_0300', 11, $me, [], ['state' => '2026-12-01_0300']);                  // the record of another state
        mkdir("$fotos/.uso/neu");                                                                // a copy that did not end
        symlink("$tmp/server", "$root/Shares/evil-link");                                        // a unit that is a link out of the disk
        ufState($root, "Shares/new\nline", '2026-12-01_0300', 1, $me);                           // a name with a line break
        ufState($root, 'Apps/nextcloud', '2026-12-09_0300', 4, $me, ['appdata/nextcloud/config.php' => '<?php'],
            ['unit' => ['kind' => 'app', 'name' => 'Nextcloud', 'place' => false], 'parts' => ['appdata/nextcloud'], 'live' => ['appdata/nextcloud']]);
        ufState($root, 'Flash', '2026-12-09_0300', 2, $me, ['config/ident.cfg' => 'NAME="Tower"']);
        symlink('/etc/passwd', "$fotos/2026-12-01_0300/passwd");                                 // content: links, a set-uid file
        chmod("$fotos/2026-12-01_0300/a.jpg", 04755);
        $before = [$w['tree']("$tmp/disk"), $w['tree']("$tmp/server")];

        // judged one by one
        $rec = fn (array $more, string $dir = 'Shares/Fotos', string $state = '2026-12-01_0300'): bool => rsfRecord((string) json_encode(ufRecord($dir, $state, 1, $me, $more)), $dir, $state, [$me]) !== null;
        same('usb files states: a record counts only in exactly the engine\'s shape, for this folder, this state and this server',
            [true, false, false, false, false, false, false, false, false, false, false, false, true],
            [$rec([]), $rec(['complete' => false]), $rec(['v' => 2]), $rec(['seq' => 0]), $rec(['seq' => '1']), $rec(['server_id' => str_repeat('e', 16)]), $rec(['parts' => ['a/../b']]),
             $rec(['live' => ["a\nb"]]), $rec(['missed' => [['path' => 'a', 'from' => 'yesterday']]]), $rec(['run' => "x\0y"]), $rec(['unit' => ['kind' => 'app', 'name' => 'Fotos']]),
             $rec(['bytes' => -1]), $rec(['unit' => ['kind' => 'app', 'name' => 'Any Name', 'place' => false]], 'Apps/nextcloud')]);
        same('usb files states: a state\'s name is a date that exists', [true, false, false, false], [rsfStateName('2026-12-01_0300'), rsfStateName('2026-13-01_0300'), rsfStateName('2026-12-01_2460'), rsfStateName("2026-12-01_0300\n")]);

        // nothing known yet, nothing mounted: the list is empty, the row says so
        same('usb files states: before any look or backup nothing is known - and nothing is mounted to find out', [null, []], [rsfList(rsfCtx(UF_ID)), $w['log']()]);

        // the look: each unit says that it goes on - the limit is for a disk that falls silent, not for the whole (review F4, point 6)
        $GLOBALS['runApartOut'] = fopen('php://temp', 'w+');
        rsfScan("$tmp/disk", 'Tower', [$me]);
        rewind($GLOBALS['runApartOut']);
        $beats = (string) stream_get_contents($GLOBALS['runApartOut']);
        unset($GLOBALS['runApartOut']);
        same('usb files states: the look says with every unit that it goes on', str_repeat('b' . pack('N', 4) . pack('N', TARGET_MOUNT_WAIT), 3), $beats);
        $list = rsfLook(UF_ID);
        rsfReleaseAll();
        $units = array_column($list['units'], null, 'dir');
        same('usb files states: the units come from the folders - the share, the app, the flash; a link out of the disk and a name with a line break are none',
            ['Shares/Fotos', 'Apps/nextcloud', 'Flash'], array_keys($units), json_encode($list));
        same('usb files states: of ten dated folders two are states (by their running number); the others are shown as «without a valid record», the copy that did not end as unfinished',
            [['2026-12-09_0300', '2026-12-01_0300'], ['2026-12-11_0300', '2026-12-10_0300', '2026-12-08_0300', '2026-12-07_0300', '2026-12-06_0300', '2026-12-05_0300', '2026-12-03_0300', '2026-12-02_0300'], true],
            [array_column($units['Shares/Fotos']['states'], 'state'), $units['Shares/Fotos']['unclear'], $units['Shares/Fotos']['unfinished']]);
        same('usb files states: what nobody here made is counted, never read: the unit that is a link, the name with a line break, the dated link', 3, $list['odd']);
        $s9 = $units['Shares/Fotos']['states'][0];
        same('usb files states: a suspicious state, files not read, parts copied while running - shown as such', [true, 2, true, false], [$s9['suspect'], $s9['missed'], $s9['live'], $units['Shares/Fotos']['states'][1]['suspect']]);
        same('usb files states: an app\'s unit by its package folder, with its name and parts', ['Nextcloud', 'app', ['appdata/nextcloud']], [$units['Apps/nextcloud']['name'], $units['Apps/nextcloud']['kind'], $units['Apps/nextcloud']['parts']]);
        $c = ['fs' => ['cache' => 'xfs']];
        $am = rsFilesStates('/mnt/user/appdata/nextcloud', ['kind' => 'app', 'name' => 'Nextcloud', 'id' => 'nextcloud'], $c);
        same('usb files states: an app\'s folder - the state of the app\'s own unit, the folder below its share in it', [['usb:' . UF_ID . ':a:2026-12-09_0300'], "$tmp/root/" . UF_ID . '/Tower/Apps/nextcloud/2026-12-09_0300/appdata/nextcloud'],
            [array_column($am, 'id'), $am[0]['path'] ?? null]);
        same('usb files states: … by its name, not by its package\'s folder: of two names that come out the same the place and the disk can give the suffix to different ones', [1, 0],
            [count(rsFilesStates('/mnt/user/appdata/nextcloud', ['kind' => 'app', 'name' => 'Nextcloud', 'id' => 'nextcloud-a1b2c3'], $c)), count(rsFilesStates('/mnt/user/appdata/nextcloud', ['kind' => 'app', 'name' => 'next cloud', 'id' => 'nextcloud'], $c))]);
        same('usb files states: the look changed nothing - not on the disk, not on the server; the disk is let go', [$before, null], [[$w['tree']("$tmp/disk"), $w['tree']("$tmp/server")], $w['mounted']()]);
        same('usb files states: his own list is root\'s alone, in his data folder', 0600, fileperms(rsfListFile(UF_ID)) & 0777);
        $w['log']();

        // the engine's list (the disk in a drawer): shown with nothing mounted, in the same shape
        unlink(rsfListFile(UF_ID));
        @mkdir("$tmp/state/target-" . UF_ID, 0700, true);
        $engine = ['v' => 1, 'id' => UF_ID, 'fs_uuid' => UF_UUID, 'folder' => 'Tower', 'server_id' => $me, 'run' => '20261209-0300', 'time' => 1765245600, 'size' => 4000000000000, 'free' => 3000000000000,
            'keep' => '7 4 6', 'odd' => 3, 'others' => [], 'oldest' => ['unit' => 'Shares/Fotos', 'time' => 1765245600],
            'units' => [['dir' => 'Shares/Fotos', 'kind' => 'share', 'name' => 'Fotos', 'place' => false, 'current' => true, 'newest' => '2026-12-09_0300', 'confirmed' => 0, 'missed' => [['path' => 'album/b.jpg', 'from' => null]],
                'hidden' => [], 'unclear' => ['2026-12-03_0300', '../x'], 'unfinished' => ['since' => 1765245000, 'tries' => 1], 'last' => ['run' => '20261209-0300', 'result' => 'ok'],
                'states' => [['state' => '2026-12-09_0300', 'seq' => 9, 'run' => '20261209-0300', 'finished' => 1765246200, 'source_time' => 1765245600, 'files' => 1, 'bytes' => 2, 'missed' => 2, 'hidden' => 0, 'vanished' => 0,
                              'live' => ['album'], 'suspect' => ['why' => ['files']], 'open' => true, 'frozen' => false, 'doubt' => true],
                             ['state' => '2026-12-01_0300', 'seq' => 1, 'run' => '20261201-0300', 'finished' => 1764554400, 'source_time' => 1764554400, 'files' => 2, 'bytes' => 2, 'missed' => 0, 'hidden' => 0, 'vanished' => 0,
                              'live' => [], 'suspect' => ['why' => ['files']], 'open' => false, 'frozen' => false, 'doubt' => false],
                             ['state' => 'not a state', 'seq' => 3]]],
                ['dir' => '../../etc', 'kind' => 'share', 'name' => 'etc', 'states' => []], ['dir' => "Shares/a\nb", 'kind' => 'share', 'name' => 'x', 'states' => []]]];
        file_put_contents("$tmp/state/target-" . UF_ID . '/states.json', json_encode($engine));
        unlink("$tmp/uuid/" . UF_UUID);                                  // the disk lies in a drawer
        $l = rsfList(rsfCtx(UF_ID));
        same('usb files states: the engine\'s list read in his one shape - only units and states of the right form, a loss nobody confirmed is «suspicious», a confirmed one not',
            ['run', ['Shares/Fotos'], ['2026-12-09_0300', '2026-12-01_0300'], [true, false], [true, false], ['2026-12-03_0300'], true],
            [$l['source'] ?? null, array_column($l['units'] ?? [], 'dir'), array_column($l['units'][0]['states'] ?? [], 'state'), array_column($l['units'][0]['states'] ?? [], 'suspect'),
             array_column($l['units'][0]['states'] ?? [], 'doubt'), $l['units'][0]['unclear'] ?? null, $l['units'][0]['unfinished'] ?? null]);
        $row = array_values(array_filter(rstState(['enabled' => false], rsEngine([]), [])['rows'], fn ($r) => $r['key'] === UF_ID))[0] ?? [];
        same('usb files states: the row of a disk that is not plugged in - its states all the same, the newest, the suspicious and the unfinished ones counted; nothing mounted',
            [false, 1, 2, 1765245600, 1, 1, []], [$row['present'] ?? null, $row['list']['units'] ?? null, $row['list']['states'] ?? null, $row['list']['newest'] ?? null, $row['list']['suspect'] ?? null,
             $row['list']['unfinished'] ?? null, $w['log']()]);
        $st = rsfStates(['target' => UF_ID]);
        same('usb files states: «States…» with nothing mounted', [true, false, 1, []], [$st['ok'], $st['present'], count($st['list']['units'] ?? []), $w['log']()]);
        same('usb files states: «Read anew» without the disk - plug it in', 'restore_files_absent', $w['try'](fn () => rsfStates(['target' => UF_ID, 'read' => true])));
        // another disk's list under this id (the target formatted anew), a list that is a link: not his
        file_put_contents("$tmp/state/target-" . UF_ID . '/states.json', json_encode(['fs_uuid' => 'aaaa-bbbb'] + $engine));
        $other = rsfList(rsfCtx(UF_ID));
        unlink("$tmp/state/target-" . UF_ID . '/states.json');
        file_put_contents("$tmp/elsewhere.json", json_encode($engine));
        symlink("$tmp/elsewhere.json", "$tmp/state/target-" . UF_ID . '/states.json');
        same('usb files states: a list of another disk, a list that is a link - not believed', [null, null], [$other, rsfList(rsfCtx(UF_ID))]);
        unlink("$tmp/state/target-" . UF_ID . '/states.json');
        file_put_contents("$tmp/state/target-" . UF_ID . '/states.json', json_encode($engine));

        // review F4, point 5: «Read anew» - his own newer look can't see a doubt on the disk: the engine's word of the same state stays, and
        // what its session.json knows since (runs that ended without a clean goodbye; one never closed - while a backup runs it is just that one)
        symlink("$tmp/dev-sdx1", "$tmp/uuid/" . UF_UUID);
        $GLOBALS['rs']['target_backup_runs'] = false;
        $doubt = fn (): array => array_column(rsfList(rsfCtx(UF_ID))['units'][0]['states'], 'doubt', 'state');
        $read = rsfLook(UF_ID);
        rsfReleaseAll();
        same('usb files states: read anew - the state the engine holds in doubt still is, the other one not; nothing of it for the page but that',
            ['look', [true, false], false], [$read['source'], array_column($read['units'][0]['states'], 'doubt'), isset($read['units'][0]['states'][0]['run'])], json_encode($read));
        $session = "$tmp/state/target-" . UF_ID . '/session.json';
        $runs = [];
        $fotos2 = ['2026-12-09_0300' => true, '2026-12-01_0300' => true];
        foreach (['an unclean run' => ['run' => '20261210-0300', 'open' => false, 'unclean' => ['20261201-0300']],
                  'a run never closed' => ['run' => '20261201-0300', 'open' => true, 'unclean' => []],
                  'on one of its disks' => ['run' => 'x', 'open' => false, 'unclean' => [], 'disks' => [str_repeat('a1', 8) => ['run' => '20261201-0300', 'open' => true, 'unclean' => []]]],
                  'all closed well' => ['run' => '20261201-0300', 'open' => false, 'unclean' => []],
                  'another disk\'s' => ['run' => 'x', 'open' => false, 'unclean' => ['20261201-0300'], 'fs_uuid' => 'aaaa-bbbb'],
                  // round 4 (K4): in doubt only for want of notes, its session's clean end said on the disk - compared by the backup, not «in doubt» here
                  'unclean but trusted' => ['run' => '20261210-0300', 'open' => false, 'unclean' => ['20261201-0300'], 'trusted' => ['20261201-0300']]] as $what => $s) {
            file_put_contents($session, json_encode($s + ['v' => 1, 'fs_uuid' => UF_UUID]));
            $runs[$what] = array_intersect_key($doubt(), $fotos2) === $fotos2;
        }
        file_put_contents($session, json_encode(['v' => 1, 'fs_uuid' => UF_UUID, 'run' => '20261201-0300', 'open' => true, 'unclean' => []]));
        $GLOBALS['rs']['target_backup_runs'] = true;
        $runs['open while a backup runs'] = array_intersect_key($doubt(), $fotos2) === $fotos2;
        same('usb files states: … and the runs its session.json holds as unclean or never closed, of this very disk', ['an unclean run' => true, 'a run never closed' => true, 'on one of its disks' => true, 'all closed well' => false,
            'another disk\'s' => false, 'unclean but trusted' => false, 'open while a backup runs' => false], $runs);
        unlink($session);
        unlink(rsfListFile(UF_ID));
        unset($GLOBALS['rs']['target_backup_runs']);
        unlink("$tmp/uuid/" . UF_UUID);
        $w['log']();

        // moments: from the list, nothing mounted; looked into only once picked
        $ms = rsFilesStates('/mnt/user/Fotos/album', null, $c);
        same('usb files states: a share\'s folder - its states as moments, each with where it would lie on the disk, with nothing mounted',
            [["usb:" . UF_ID . ':s:2026-12-09_0300', "usb:" . UF_ID . ':s:2026-12-01_0300'], "$tmp/root/" . UF_ID . '/Tower/Shares/Fotos/2026-12-09_0300/album', "$tmp/root/" . UF_ID . '/Tower/Shares/Fotos/2026-12-09_0300', false, []],
            [array_column($ms, 'id'), $ms[0]['path'] ?? null, $ms[0]['top'] ?? null, $ms[0]['usb']['present'] ?? null, $w['log']()]);
        $all = rsMoments([], $ms);
        same('usb files states: among his moments they carry what the page says of them, and are not looked into while the disk isn\'t open', [true, 'album', null],
            [$all[0]['usb']['suspect'] ?? null, $all[0]['usb']['sub'] ?? null, rsfMomentHolds($all[0], false)]);
        same('usb files states: picked while the disk is not plugged in - «plug in the USB disk», nothing else', 'restore_files_absent', rsfMomentOpen($all[0], false)['key'] ?? null);
        rsfReleaseAll();

        // plugged in: the state read again - folder and record, the running number the list showed
        symlink("$tmp/dev-sdx1", "$tmp/uuid/" . UF_UUID);
        $no = rsfMomentOpen($all[0], false, $notes);
        same('usb files states: picked - opened, read again, and the plan is told what the record says of this folder: one file not read, a part copied while running, the loss, the doubt',
            [null, ['note.usb_from', 'note.usb_missed', 'note.usb_live', 'note.usb_suspect', 'note.usb_doubt', 'note.usb_plain'], 1, 'album/b.jpg', ['kopia']],
            [$no, array_column($notes, 'key'), $notes[1]['params']['n'] ?? null, $notes[1]['params']['names'] ?? null, rsfMomentHolds($all[0], false)], json_encode($notes));
        rsfReleaseAll();
        $old = rsMoments([], rsFilesStates('/mnt/user/Fotos', null, $c))[0];
        rsfMomentOpen($old, false, $notes);
        same('usb files states: the whole share from that state - both files not read are named, one of them is here from an earlier state', ['note.usb_missed', 2], [$notes[1]['key'] ?? null, $notes[1]['params']['n'] ?? null]);
        rsfReleaseAll();
        // the list lied about the running number, the record changed since, the folder gone: not as listed
        $lied = $all[0];
        $lied['usb']['seq'] = 8;
        $gone = $all[0];
        $gone['usb']['state'] = '2026-12-03_0300';
        $out = $all[0];
        $out['usb']['unit'] = 'Shares/evil-link';
        $up = $all[0];
        $up['usb']['unit'] = 'Shares/..';
        same('usb files states: what counts is the folder and its record on the disk - another running number, a state without a valid record, a unit that is a link or a way out: refused',
            ['restore_files_state', 'restore_files_state', 'restore_files_state', 'restore_files_state'],
            array_map(function ($m) { $r = rsfMomentOpen($m, false)['key'] ?? null; rsfReleaseAll(); return $r; }, [$lied, $gone, $out, $up]));
        same('usb files states: after all of it the disk and the server are as they were, the disk let go', [$before, null], [[$w['tree']("$tmp/disk"), $w['tree']("$tmp/server")], $w['mounted']()]);
    } finally {
        $w['stop']();
    }
}

/**
 * A plan from a state: the whole share into the empty share (F3's copy with `target` set). The disk's own two steps stand
 * around the copy; the job looks at the state once more; what a stranger's disk carries (a link out of it, a set-uid
 * file, a device, a FIFO, a name with a line break) arrives as harmless content or not at all, and the disk is never written.
 */
function testUsbFilesRestorePlan(): void
{
    if (posix_geteuid() !== 0) {
        check('usb files plan: root only - not looked at here', true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-ufplan-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        file_put_contents("$s/local.txt", 'from the local snapshot');
    });
    $tmp = (string) realpath($tmp);
    $u = ufWorld("$tmp/usb");
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $me = $u['server'];
        $disk = "$tmp/usb/disk";
        $state = '2026-12-10_0300';
        $files = ['a.txt' => 'a from the disk', 'd/b.txt' => 'b from the disk', "new\nline.txt" => 'a name with a line break', 'suid' => "#!/bin/sh\n", 'sgid' => "#!/bin/sh\n"];
        ufState("$disk/Tower", 'Shares/zzfill', $state, 3, $me, $files, ['files' => 4, 'bytes' => 77]);
        $top = "$disk/Tower/Shares/zzfill/$state";
        chmod("$top/suid", 04755);
        chmod("$top/sgid", 02755);
        chmod($top, 0777);                            // the share's own top folder as here
        chmod("$top/d", 02775);                       // a share's folder with set-gid on purpose
        symlink('/etc/passwd', "$top/passwd");
        posix_mkfifo("$top/fifo", 0600);
        posix_mknod("$top/null", POSIX_S_IFCHR | 0666, 1, 3);
        $live = $w['live'];
        $id = "usb:" . UF_ID . ":s:$state";
        $plan = function (bool $wake = false) use ($w, $id): array {
            $c = $w['ctx'];
            try {
                return rsPlanSeal(rsfPlanWrap(rsPlanFilesFor('/mnt/user/zzfill', $id, 'swap', $wake, $w['owner'], '20261214-170000', $c)), '20261214-170000');
            } finally {
                rsfReleaseAll();
            }
        };
        same('usb files plan: nothing known of the disk yet - no such moment', 'unknown_target', $u['try'](fn () => $plan()['kind']));
        rsfLook(UF_ID);
        rsfReleaseAll();
        $before = [$u['tree']($disk), $u['tree']("$tmp/usb/server")];
        $u['log']();

        // asleep, not plugged in: said in the plan, nothing mounted, nothing planned
        file_put_contents("$tmp/usb/devs.ini", "[\"dev1\"]\ndevice=\"sdx\"\nspundown=\"1\"\n");
        $p = $plan();
        same('usb files plan: the disk asleep - said, «wake» offered, never woken by the preview', [['restore_files_asleep'], ['USB Wohnzimmer'], [], []],
            [array_column($p['blockers'], 'key'), $p['options']['asleep'] ?? null, $p['steps'], $u['log']()]);
        same('usb files plan: … with «wake» ticked it is read', [], array_column($plan(true)['blockers'], 'key'));
        file_put_contents("$tmp/usb/devs.ini", "[\"dev1\"]\ndevice=\"sdx\"\nspundown=\"0\"\n");
        unlink("$tmp/usb/uuid/" . UF_UUID);
        $u['log']();
        $p = $plan();
        same('usb files plan: not plugged in - «plug in the USB disk»', [['restore_files_absent'], 'USB Wohnzimmer', []], [array_column($p['blockers'], 'key'), $p['blockers'][0]['params']['name'] ?? null, $u['log']()]);
        symlink("$tmp/usb/dev-sdx1", "$tmp/usb/uuid/" . UF_UUID);

        $p = $plan();
        $src = "$tmp/usb/root/" . UF_ID . "/Tower/Shares/zzfill/$state";
        $copy = array_values(array_filter($p['steps'], fn ($s) => $s['do'] === 'copy'))[0] ?? [];
        same('usb files plan: the whole share into the empty share - the disk\'s own steps around the one copy, the state named with its running number',
            [[], ['files_open', 'copy', 'files_close'], [['unit' => 'Shares/zzfill', 'state' => $state, 'seq' => 3]], UF_ID], [$p['blockers'], array_column($p['steps'], 'do'), $p['steps'][0]['states'] ?? null, $p['steps'][0]['target'] ?? null], json_encode($p));
        same('usb files plan: the copy reads the state\'s folder, as a backup target\'s (exit 23 by name) and as another server\'s word', [true, [$src], UF_ID, true, $w['user']],
            [!empty($copy['fill']), $copy['sources'] ?? null, $copy['target'] ?? null, $copy['foreign'] ?? null, $copy['to'] ?? null]);
        same('usb files plan: the room is known without a du on the disk; the plan says where it comes from', [false, true, true],
            [$p['sizes']['measuring'] ?? null, (int) ($p['sizes']['need'] ?? 0) > 0, in_array('note.usb_from', array_column($p['notes'], 'key'), true)], json_encode($p['sizes']));
        same('usb files plan: the preview let the disk go again, and nothing is queued to be measured there', [null, []], [$u['mounted'](), array_values(array_filter($GLOBALS['rs']['du']['queue'] ?? [], fn ($q) => str_contains((string) $q, '/usb/')))]);
        same('usb files plan: the row says «being read» only while it is', false, rstReading(UF_ID));

        // the job
        $run = function (array $p, string $jid): array {
            $j = fillJournal($p, $jid);
            foreach (array_keys($j['steps']) as $i) {
                $j['steps'][$i]['state'] = 'running';
                $res = rsStep($j, $i);
                $j['steps'][$i] = array_merge($j['steps'][$i], $res);
                if ($res['state'] === 'failed') {
                    break;
                }
            }
            rsfReleaseAll();                                    // as the job's end does
            rsJournalWrite($j);
            return $j;
        };
        // the state is another one by now (its record rewritten): the job's own look refuses, nothing copied
        $json = "$disk/Tower/Shares/zzfill/.uso/$state.json";
        $good = (string) file_get_contents($json);
        file_put_contents($json, json_encode(ufRecord('Shares/zzfill', $state, 4, $me)));
        $j = $run($p, '20261214-170000-f401');
        same('usb files plan: the state changed since the preview - the job stops at its first step, the share stays empty, the disk is let go',
            ['failed', 'files_state_changed', 'pending', false, null], [$j['steps'][0]['state'], $j['steps'][0]['note'] ?? null, $j['steps'][1]['state'], rsDirHasEntries($live), $u['mounted']()]);
        file_put_contents($json, $good);
        unlink("$tmp/usb/uuid/" . UF_UUID);
        $j = $run($p, '20261214-170000-f402');
        same('usb files plan: the disk pulled before the job began - not ready, nothing copied', ['failed', 'target_not_ready', false], [$j['steps'][0]['state'], $j['steps'][0]['note'] ?? null, rsDirHasEntries($live)]);
        symlink("$tmp/usb/dev-sdx1", "$tmp/usb/uuid/" . UF_UUID);
        $before = [$u['tree']($disk), $u['tree']("$tmp/usb/server")];

        $j = $run($p, '20261214-170000-f403');
        $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
        clearstatcache();
        same('usb files plan: the job - opened, copied, let go', ['ok', true, 'ok', null], [$j['steps'][0]['state'], in_array($j['steps'][1]['state'], ['ok', 'warning'], true), $j['steps'][2]['state'], $u['mounted']()], $log . json_encode($j['steps'][1]));
        same('usb files plan: the files are there, the name with a line break too', ['a from the disk', 'b from the disk', 'a name with a line break'],
            [@file_get_contents("$live/a.txt"), @file_get_contents("$live/d/b.txt"), @file_get_contents("$live/new\nline.txt")], $log);
        same('usb files plan: a link comes as the link it is and is never followed; a file\'s set-uid and set-gid bits are gone; no device and no FIFO arrive',
            [true, '/etc/passwd', 0755, 0755, false, false], [is_link("$live/passwd"), @readlink("$live/passwd"), @fileperms("$live/suid") & 07777, @fileperms("$live/sgid") & 07777, file_exists("$live/null"), file_exists("$live/fifo")], $log);
        same('usb files plan: a folder keeps its set-gid bit (not less than from a local snapshot), and what is left out is said - in the plan and in the log',
            [02775, true, true], [@fileperms("$live/d") & 07777, in_array('note.usb_plain', array_column($p['notes'], 'key'), true), str_contains($log, 'device files, FIFOs and sockets are not copied')], $log);
        same('usb files plan: the copy\'s options - from a target\'s disk the folders\' set-gid stays, from a partner\'s copy or a mix no s bit; never a file\'s capabilities', array_map(fn ($x) => ['--no-D', "--chmod=$x", '--filter=-x security.capability', '--filter=-x system.*'], ['u-s,Fg-s', 'ug-s', 'ug-s']),
            [rsfForeignOpts([$src]), rsfForeignOpts(['/mnt/addons/x/pulled/a']), rsfForeignOpts([$src, '/mnt/user/a'])]);
        same('usb files plan: nothing on the disk changed, nothing beside the share on the server', $before, [$u['tree']($disk), $u['tree']("$tmp/usb/server")]);
        same('usb files plan: what the engine\'s lock says afterwards - free', true, is_resource($h = targetBusyTake(UF_ID, $u['ctx'])) && (targetBusyFree($h) ?? true));
    } finally {
        $u['stop']();
        $w['stop']();
    }
}

/**
 * A disk this server does not know (a foreign or a new server): connected for restore without a password - read-only, noted
 * in his own data folder, never in targets.ini; two disks with one id are never read side by side; disconnected, nothing stays.
 */
function testUsbFilesRestoreConnect(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufconn-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        $old = $w['server'];
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $old, ['a.jpg' => 'a']);
        ufState("$tmp/disk/Tower", 'Shares/UnraidSecretaryOffice', '2026-12-01_0300', 1, $old, ['backup/server/run.json' => '{}'], ['unit' => ['kind' => 'share', 'name' => 'UnraidSecretaryOffice', 'place' => true]]);
        ufState("$tmp/disk/Tower", 'Shares/Mine', '2026-12-01_0300', 1, (string) targetServerId($w['ctx']));        // a record of THIS server on the old one's disk: not the old server's word
        $before = [$w['tree']("$tmp/disk"), $w['tree']("$tmp/server"), (string) file_get_contents("$tmp/targets.ini")];
        $w['log']();
        $r = rsfConnect(['disk' => UF_UUID]);
        $c = rsfConnections()[UF_ID] ?? [];
        same('usb files connect: connected for restore - no password, what the marker says noted in his own file (root\'s alone)',
            ['ro-' . UF_ID, UF_UUID, 'Tower', $old, 'OldBox', 0600], [$r['target'] ?? null, $c['fs_uuid'] ?? null, $c['folder'] ?? null, $c['server_id'] ?? null, $c['server_name'] ?? null, fileperms(rsfFile()) & 0777]);
        same('usb files connect: the disk was mounted read-only for it and let go; nothing on it, in targets.ini or on the server changed',
            [['mount ' . TARGET_MOUNT_OPTS . ',ro', 'umount'], null, $before], [$w['log'](), $w['mounted'](), [$w['tree']("$tmp/disk"), $w['tree']("$tmp/server"), (string) file_get_contents("$tmp/targets.ini")]]);
        $row = array_values(array_filter(rstState(['enabled' => false], rsEngine([]), [])['rows'], fn ($x) => $x['key'] === 'ro-' . UF_ID))[0] ?? [];
        $l = rsfList(rsfCtx('ro-' . UF_ID));
        same('usb files connect: on his page - read-only, of the old server, its states listed (only records of the server the marker names), the backup place among them',
            ['files', false, 'OldBox', 2, 2, ['Shares/Fotos', 'Shares/Mine', 'Shares/UnraidSecretaryOffice'], [1, 0, 1], true],
            [$row['mode'] ?? null, $row['own'] ?? null, $row['server'] ?? null, $row['list']['states'] ?? null, count(array_filter($l['units'] ?? [], fn ($u) => (bool) $u['states'])),
             array_column($l['units'] ?? [], 'dir'), array_map(fn ($u) => count($u['states']), $l['units'] ?? []), $l['units'][2]['place'] ?? null], json_encode($l));
        same('usb files connect: a second connect of the same disk - said', 'restore_target_connected', $w['try'](fn () => rsfConnect(['disk' => UF_UUID])));

        // the marker changed since (another folder): the connection reads nothing any more
        $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(['folder' => 'Other'] + $m));
        same('usb files connect: the marker another one than when it was connected - not read', 'restore_files_marker', $w['try'](fn () => rsfLook('ro-' . UF_ID)));
        // review W9: … its marker naming yet another server by now (taken over there): a connection is read only as the server it noted -
        // never as «this server's own disk with another server's mark»; nothing noted of it for the desks
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(['server_id' => str_repeat('e', 16), 'server_name' => 'NewBox'] + $m));
        same('usb files connect: its marker naming another server than the one noted - not read, nothing noted', ['restore_files_marker', null, false],
            [$w['try'](fn () => rsfLook('ro-' . UF_ID)), $GLOBALS['rs']['files_other'][UF_ID] ?? null, file_exists("$tmp/state/target-" . UF_ID . '/marker.json')]);
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m));
        $before[0] = $w['tree']("$tmp/disk");

        // while a restore reads it: not disconnected; then: nothing of it stays
        rsfHold('ro-' . UF_ID);
        same('usb files connect: held open by a request - «Disconnect» waits', 'restore_target_busy', (function () { try { return rsfDisconnect('ro-' . UF_ID); } catch (Problem $p) { return $p->key; } })());
        rsfReleaseAll();
        same('usb files connect: «Disconnect» - his note and his list gone, the disk untouched', [true, [], false, $before[0]],
            [rstDisconnect('ro-' . UF_ID)['ok'] ?? null, rsfConnections(), file_exists(rsfListFile('ro-' . UF_ID)), $w['tree']("$tmp/disk")]);

        // two disks with one id: the one that is this server's target, and a stranger carrying the same id
        file_put_contents("$tmp/targets.ini", "[target \"" . UF_ID . "\"]\nkind = usb\nmode = files\nname = Mine\nfs_uuid = aaaa-bbbb\nfolder = Tower\n");
        same('usb files connect: a disk with the id of one of this server\'s targets, but another disk - never both under one id', 'restore_files_twin', $w['try'](fn () => rsfConnect(['disk' => UF_UUID])));
        file_put_contents("$tmp/targets.ini", '');
        // a disk that names a folder which is a link out of it: connected never
        rename("$tmp/disk/Tower", "$tmp/disk/Tower.real");
        symlink("$tmp/server", "$tmp/disk/Tower");
        same('usb files connect: the marker\'s folder is a link out of the disk - refused, and no note of it kept', ['restore_files_marker', []], [$w['try'](fn () => rsfConnect(['disk' => UF_UUID])), rsfConnections()]);
        same('usb files connect: after all of it the server is as it was', $before[1], $w['tree']("$tmp/server"));
    } finally {
        $w['stop']();
    }
}

/**
 * Mr. Backupsy's page items the engine writes already (F4, point 2): the unit whose newest state lies furthest back, and
 * what the last run held until someone says «That's intended…» - the engine's keys for it, only from exact shapes.
 */
function testUsbFilesPageItems(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufitems-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    @mkdir("$tmp/state/target-" . UF_ID, 0700, true);
    try {
        $t = ['kind' => 'usb', 'mode' => 'files', 'fs_uuid' => UF_UUID, 'folder' => 'Tower', 'ok' => true];
        $res = ['v' => 1, 'id' => UF_ID, 'result' => 'warnings', 'whole' => false, 'oldest_copy' => 1764554400, 'oldest_unit' => 'Apps/notes'];
        $last = fn (string $code, string $value, string $result = 'held'): array => ['run' => '20261209-0300', 'result' => $result, 'code' => $code, 'value' => $value];
        $unit = fn (string $dir, array $last, bool $current = true): array => ['dir' => $dir, 'kind' => 'share', 'name' => 'x', 'current' => $current, 'last' => $last, 'states' => []];
        $write = fn (array $units, array $more = []) => file_put_contents("$tmp/state/target-" . UF_ID . '/states.json',
            json_encode($more + ['v' => 1, 'id' => UF_ID, 'fs_uuid' => UF_UUID, 'folder' => 'Tower', 'units' => $units]));
        $ask = function () use ($t, &$res, $tmp): array {
            return array_intersect_key(backupTargetFiles(UF_ID, $t, $res, ['state' => "$tmp/state"]), array_flip(['oldest_copy', 'oldest_unit', 'whole', 'held']));
        };
        same('usb files items: no list of the disk yet - the last step\'s word alone', ['oldest_copy' => 1764554400, 'oldest_unit' => 'Apps/notes', 'whole' => false, 'held' => []], $ask());
        $write([$unit('Shares/Fotos', $last('empty', 'Fotos')), $unit('Apps/notes', $last('gone', 'appdata/notes')), $unit('Shares/Media', $last('disk_missing', 'disk3,cache2')),
                $unit('Shares/Ok', $last('', '', 'ok')), $unit('Shares/Old', $last('empty', 'Old'), false), $unit('Shares/Odd', $last('odd', 'Shares/Odd')),
                $unit('Shares/Up', $last('empty', '../etc')), $unit('Shares/Abs', $last('gone', '/etc')), $unit('Shares/Nl', $last('empty', "a\nb")), $unit('../x', $last('empty', 'x')),
                $unit('Shares/Disk', $last('disk_missing', 'disk1; touch hit,cache'))]);
        same('usb files items: held for a word of the user\'s - an empty or a gone folder by `empty:`, a disk or pool by `base:`; nothing for a unit nobody backs up, a reason no word answers, a path that leads out, a name that is none',
            [['unit' => 'Shares/Fotos', 'code' => 'empty', 'value' => 'Fotos', 'keys' => ['empty:Fotos']], ['unit' => 'Apps/notes', 'code' => 'gone', 'value' => 'appdata/notes', 'keys' => ['empty:appdata/notes']],
             ['unit' => 'Shares/Media', 'code' => 'disk_missing', 'value' => 'disk3,cache2', 'keys' => ['base:disk3', 'base:cache2']],
             ['unit' => 'Shares/Disk', 'code' => 'disk_missing', 'value' => 'disk1; touch hit,cache', 'keys' => ['base:cache']]], $ask()['held']);
        $write([$unit('Shares/Fotos', $last('empty', 'Fotos'))], ['fs_uuid' => 'aaaa-bbbb']);
        same('usb files items: the list of another disk under this id says nothing', [], $ask()['held']);
        $res = ['oldest_copy' => -5, 'oldest_unit' => "Shares/a\nb", 'whole' => 'yes'];
        same('usb files items: a step\'s word in another shape is not shown', [null, null, false], [$ask()['oldest_copy'], $ask()['oldest_unit'], $ask()['whole']]);
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/** What the page says of a copy from a USB disk (F6c): paths as one knows them with the whole one as the line's title, what a copy held, what is removed for good */
function testUsbFilesPageWords(): void
{
    $node = testsNode();
    if ($node === '') {
        check('usb files words: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('ufwords');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const strings = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const T = (k, p) => { const x = strings[k]; return (typeof x === 'object' ? x.other : x === undefined ? `?${k}` : x).replace(/\{(\w+)\}/g, (_, n) => (p && p[n] !== undefined ? p[n] : `{${n}}`)); };
const el = (tag, cls, t) => ({ tag, className: cls || '', textContent: t == null ? '' : String(t), children: [], style: {}, dataset: {}, title: '', addEventListener() {},
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {} });
const text = (n) => (typeof n === 'string' ? n : n.textContent + (n.children || []).map(text).join(''));
const all = (n, tag) => (typeof n === 'string' ? [] : [...(n.tag === tag ? [n] : []), ...n.children.flatMap((c) => all(c, tag))]);
globalThis.Office = { scope: () => T, t: T, el, store: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {},
  sections: () => ({ places: () => [] }), has: (k) => k.replace(/^restore\./, '') in strings,
  fmt: { size: (b) => b + ' B', relative: (t) => 'rel ' + t, date: (t) => 'date ' + t, time: (t) => 'T' + t, duration: (s) => s + 's' } };
(0, eval)(fs.readFileSync(process.argv[4], 'utf8'));
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const r = OFFICE_DESK_TESTS.restore;
const at = '/mnt/addons/UnraidSecretaryOffice/targets/5e1f00d5/Tower/';
const copy = (from, more = {}) => r.stepText({ do: 'copy', from, sources: [from], to: '/mnt/user/x', ...more });
const plans = JSON.parse(fs.readFileSync(process.argv[5], 'utf8'));
const lines = (p) => all(r.previewView(p), 'li').map((x) => [text(x), x.title]);
const parts = (p) => all(r.previewView(p), 'div').filter((x) => x.className === 'rs-part-title').map(text);
const found = (p) => r.foundText({ vms: ['–'], refused: ['–'], apps: ['–'], dumps: [], ...p });
console.log(JSON.stringify({
  copy: [copy(at + 'VMs/win/2026-11-03_0300/domains/win'), copy(at + 'Shares/Fotos/2026-11-03_0300/2024/a b.jpg'), copy(at + 'Shares/Fotos/2026-11-03_0300'), copy(at + 'Flash/2026-11-03_0300/config'),
    copy(at + 'Apps/web/2026-11-03_0300/appdata/web', { continue: true }), copy('/mnt/cache/x'), copy(at + 'odd/x')],
  vm: lines(plans.vm).filter((x) => /win/.test(x[0])).slice(0, 4),
  journal: r.stepText(plans.vm.steps.find((s) => s.do === 'files_start')),
  path: Object.values(plans).some((p) => (p.steps || []).some((s) => r.stepText(s).includes('/targets/'))),
  found: [found(plans.stk_journal.steps[3].params), found({ apps: ['a (b) (template put) · dumps: x.sql.gz, y.sql.gz', 'c (template left as it is)', 'd (no template)'], vms: ['vmA', 'vmC (fitted to this server: machine, cpu)'], refused: ['vmB (a VM of that name is here)', 'vmD (copy only)'] }),
    found({ apps: ['something else'] })],
  drop: [{ steps: [], aside: [{ what: 'drop', from: 'p/x', to: '' }] }, { steps: [], aside: [{ what: 'putback', from: '/a', to: '/b' }, { what: 'drop', from: 'p/x', to: '' }] }, { steps: [], aside: [{ what: 'putback', from: '/a', to: '/b' }] }].map((p) => [parts(p), lines(p).map((x) => x[0])]),
}));
JS);
    $say = fn (string $lang): array|string => json_decode($raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/restore/desk.js') . ' '
        . escapeshellarg(OFFICE_WEB . "/desks/restore/lang/$lang.json") . ' ' . escapeshellarg(testsRunHelpersJs($tmp)) . ' ' . escapeshellarg(OFFICE_DIR . '/tests/ui/states/restore-usb-start.json') . ' 2>&1'), true) ?: $raw;
    $r = $say('de');
    $raw = is_string($r) ? $r : (string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $r = is_array($r) ? $r : [];
    same('usb files words: a copy from a USB disk by its folder, in a share the share first; another path as before', [
        'Von der USB-Disk kopieren: domains/win → /mnt/user/x', 'Von der USB-Disk kopieren: Fotos/2024/a b.jpg → /mnt/user/x', 'Von der USB-Disk kopieren: Fotos → /mnt/user/x', 'Von der USB-Disk kopieren: Flash/config → /mnt/user/x',
        'Den Rest von der USB-Disk kopieren: appdata/web → /mnt/user/x', '/mnt/cache/x kopieren → /mnt/user/x', '/mnt/addons/UnraidSecretaryOffice/targets/5e1f00d5/Tower/odd/x kopieren → /mnt/user/x'], $r['copy'] ?? $raw);
    same('usb files words: … the whole path is the line\'s title, in no step of any plan or journal', ['Von der USB-Disk kopieren: domains/win → /mnt/user/domains/win',
        '/mnt/addons/UnraidSecretaryOffice/targets/5e1f00d5/Tower/VMs/win/2026-11-03_0300/domains/win kopieren → /mnt/user/domains/win', false], [...($r['vm'][1] ?? [$raw]), $r['path'] ?? null]);
    same('usb files words: the VM\'s disk paths - the plan points at its folded part, the journal (it has none) says only that they were fitted', [true, true, false],
        [str_contains($r['vm'][3][0] ?? $raw, '(ihre Disk-Pfade: siehe Einzelheiten)'), str_contains($r['journal'] ?? '', '(ihre Disk-Pfade an diesen Server angepasst)'), str_contains($r['journal'] ?? '', 'Einzelheiten')]);
    same('usb files words: what a copy held - only what there is, from the journal\'s lines as the partner\'s start writes them, too; a line it doesn\'t know as it stands', ['In der Kopie gefunden: App stk (Compose-Stack).',
        'In der Kopie gefunden: App a (b) (Template abgelegt; Dumps: x.sql.gz, y.sql.gz), App c (ihr Template nicht abgelegt), App d (ohne Template), VM vmA (definiert), VM vmC (definiert, an diesen Server angepasst), '
        . 'VM vmB (nicht definiert: eine VM dieses Namens gibt es hier schon), VM vmD (nicht definiert, nur ihre Dateien kopiert). Die Dumps liegen im Ordner .uso-backup/db ihrer App — nach dem Installieren einspielen.',
        'In der Kopie gefunden: something else.'], $r['found'] ?? $raw);
    same('usb files words: a dataset that is removed for good - under its own heading, and then nothing on the page says «nothing is deleted»', [
        [['Was ich endgültig entferne'], ['p/x — was die Rückholung gebracht hat, sonst nichts']],
        [['Was ich zuerst beiseitelege', 'Was ich endgültig entferne'], ['/a → /b', 'p/x — was die Rückholung gebracht hat, sonst nichts']],
        [['Was ich zuerst beiseitelege — gelöscht wird nichts'], ['/a → /b']]], $r['drop'] ?? $raw);
    foreach (['en', 'fr', 'es', 'it'] as $lang) {
        $x = $say($lang);
        $flat = is_string($x) ? $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        same("usb files words: $lang - every text is there, no placeholder left, no path of the mount outside a title and an unknown one", [true, 0, 0, 2],
            [is_array($x), preg_match('/"\?[a-z]|\?(step|found|sn|rd|aside|note)\./', $flat), preg_match('/\{[a-z_]+\}/', $flat), substr_count((string) json_encode(is_array($x) ? [$x['copy'], $x['journal'], $x['found'], $x['vm'][1]] : [], JSON_UNESCAPED_SLASHES), '/targets/')], $flat);
    }
}

/**
 * A plan's steps run one after the other as the job does (rsStep(), the first failure ends it), the disk let go at the end:
 * the journal, its result as rsJob() says it. $before: called with each step first
 */
function ufRun(array $plan, string $jid, ?callable $before = null): array
{
    $j = fillJournal($plan, $jid);
    $j['result'] = 'running';
    foreach (array_keys($j['steps']) as $i) {
        $j['steps'][$i]['state'] = 'running';
        $before !== null && $before($j['steps'][$i]);
        $res = rsStep($j, $i);
        $j['steps'][$i] = array_merge($j['steps'][$i], $res);
        if ($res['state'] === 'failed') {
            break;
        }
    }
    rsfReleaseAll();
    $st = array_column($j['steps'], 'state');
    $j['result'] = in_array('failed', $st, true) ? 'failed' : (in_array('warning', $st, true) ? 'warnings' : 'ok');
    $j['finished'] = time();
    rsJournalWrite($j);
    return $j;
}

/**
 * A server with the share zzfill (empty) and the office's share, and a real USB disk of plain files: an XFS on a loop device
 * on a device-mapper table, mounted by the office itself. $fill(<server's folder on the disk>, <its server id>) puts the
 * states there. The loop device on top reads directly, so nothing but the mount's own cache stands between a read and the
 * table. die(): every read of the disk fails from now on, the device and its mount stay (a bridge gone offline); hang(): no
 * read is answered at all; live(): as before. `key`: how his actions name the disk ($own: this server's target, else connected).
 */
function ufDisk(string $name, callable $fill, bool $own = true): array
{
    $tmp = sys_get_temp_dir() . "/office-tests-$name-" . getmypid();
    $share = BACKUP_OFFICE_SHARE;
    $w = fillServer($tmp, function (string $s): void {
    }, ['cfg' => array_fill_keys(['zzfill', $share], ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']), 'shares_ini' => array_fill_keys(['zzfill', $share], ['exclusive' => 'yes'])]);
    $tmp = (string) realpath($tmp);
    mkdir("$tmp/mnt/hazel/$share", 0777);
    symlink("$tmp/mnt/hazel/$share", "$tmp/mnt/user/$share");
    $dm = "uso$name" . getmypid();
    $down = testsDmGuard($tmp, $dm);
    $sh = fn (string $c): string => (string) shell_exec("cd $tmp && { $c\n} 2>&1");
    $saved = $GLOBALS['rs'];
    foreach (['usb/root', 'usb/uuid', 'usb/state', 'usb/data/restore', 'usb/mp'] as $d) {
        mkdir("$tmp/$d", 0700, true);
    }
    file_put_contents("$tmp/usb/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
    file_put_contents("$tmp/usb/disks.ini", '');
    file_put_contents("$tmp/usb/devs.ini", '');
    $me = (string) targetServerId(['var_ini' => "$tmp/usb/var.ini"]);
    $server = $own ? $me : str_repeat('f', 16);
    $o = $sh("truncate -s 400M disk.img; L=\$(losetup -f --show disk.img); echo \$L >l1; echo \"0 \$(blockdev --getsz \$L) linear \$L 0\" >table; dmsetup create $dm table; mkfs.xfs -q -f /dev/mapper/$dm; "
        . "mount -o noatime /dev/mapper/$dm usb/mp; mkdir usb/mp/Tower");
    $fill("$tmp/usb/mp/Tower", $server);
    file_put_contents("$tmp/usb/mp/" . TARGET_MARKER, (string) json_encode(['v' => 1, 'id' => UF_ID, 'mode' => 'files', 'server_id' => $server, 'server_name' => $own ? 'Tower' : 'OldBox',
        'created' => '2026-11-30T10:00', 'folder' => 'Tower', 'disk_id' => str_repeat('a1', 8)]));
    $o .= $sh("umount usb/mp; M=\$(losetup -f --show --direct-io=on /dev/mapper/$dm); echo \$M >l2; blkid -s UUID -o value \$M >uuid");
    $l2 = trim((string) file_get_contents("$tmp/l2"));
    $uuid = trim((string) file_get_contents("$tmp/uuid"));
    check("usb files $name: the test's own disk is there", preg_match('/^[0-9a-f-]{36}$/', $uuid) === 1 && trim((string) @file_get_contents('/sys/block/' . basename($l2) . '/loop/dio')) === '1', $o);
    symlink($l2, "$tmp/usb/uuid/$uuid");
    file_put_contents("$tmp/usb/targets.ini", $own ? "[target \"" . UF_ID . "\"]\nkind = usb\nmode = files\nname = USB Wohnzimmer\nfs_uuid = $uuid\nfolder = Tower\n" : '');
    $lsblk = (string) json_encode(['blockdevices' => [['name' => basename($l2), 'path' => $l2, 'type' => 'loop', 'size' => 400 << 20, 'fstype' => 'xfs', 'uuid' => $uuid, 'mountpoint' => null]]]);
    $ctx = ['root' => "$tmp/usb/root", 'uuid_dir' => "$tmp/usb/uuid", 'var_ini' => "$tmp/usb/var.ini", 'state' => "$tmp/usb/state", 'lsblk' => $lsblk, 'disks_ini' => "$tmp/usb/disks.ini", 'devs_ini' => "$tmp/usb/devs.ini"];
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['data' => "$tmp/usb/data/restore", 'job_file' => "$tmp/usb/data/restore-job.json", 'targets_file' => "$tmp/usb/targets.ini", 'target_ctx' => $ctx,
        'users' => fn (array $paths, array $roots): array => [[], []], 'ctx' => ['now' => []] + $w['ctx'], 'settings' => []]);
    unset($GLOBALS['rs']['target_open'], $GLOBALS['rs']['target_keep'], $GLOBALS['rs']['files_held'], $GLOBALS['rs']['files_seen'], $GLOBALS['rs']['files_req']);
    if (!$own) {
        rsfChange(function (array &$c) use ($uuid, $server): void {
            $c[UF_ID] = ['id' => UF_ID, 'fs_uuid' => $uuid, 'folder' => 'Tower', 'server_id' => $server, 'server_name' => 'OldBox', 'label' => 'USO-7e57', 'created' => '', 'connected' => time()];
        });
    }
    $key = ($own ? '' : 'ro-') . UF_ID;
    rsfLook($key);
    rsfReleaseAll();
    return ['tmp' => $tmp, 'key' => $key, 'w' => $w, 'live' => $w['live'], 'mp' => "$tmp/usb/root/" . UF_ID, 'office' => "$tmp/mnt/hazel/$share",
        'plan' => function (callable $f, string $stamp): array {
            try {
                return rsPlanSeal(rsfPlanWrap($f($stamp)), $stamp);
            } finally {
                rsfReleaseAll();
            }
        },
        'die' => function () use ($sh, $dm): void {
            $sh("echo \"0 \$(blockdev --getsz \$(cat l1)) error\" >dead; dmsetup suspend --noflush --nolockfs $dm; dmsetup load $dm dead; dmsetup resume $dm");
        },
        'hang' => function () use ($sh, $dm): void {
            $sh("dmsetup suspend --noflush --nolockfs $dm");
        },
        'live_again' => function () use ($sh, $dm): void {
            $sh("dmsetup suspend --noflush --nolockfs $dm; dmsetup load $dm table; dmsetup resume $dm");
        },
        'stop' => function () use ($w, $down, $saved, $sh, $dm, $name): void {
            $sh("dmsetup resume $dm");
            rsfReleaseAll();
            runLeftSweep();
            $GLOBALS['rs'] = $saved;
            $left = $down();
            check("usb files $name: the test's own disk is let go - no mount, no loop device, no device-mapper table", $left === '', $left);
            $w['stop']();
        }];
}

/** Half of the folder $dir read into the cache (and every name of it looked at), as a copy has got when its disk goes away */
function ufHalfRead(string $dir): void
{
    foreach (glob("$dir/*") ?: [] as $k => $f) {
        lstat($f);
        $k % 2 === 0 && file_get_contents($f);
    }
}

/**
 * Review F4, point 1: a disk that stops answering mid-copy and is not pulled out (its device and its mount stay). rsync then
 * ends with 23, and a listing and the marker still come from the cache - but it is not «a few files it could not read». The
 * copy failed: nothing is swapped in, the share stays «not complete» and goes on with the disk back, no place is noted.
 */
function testUsbFilesRestoreDiskDead(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'blkid')) !== '') {
        check("usb files disk dead: not run here ($no)", true);
        return;
    }
    $state = '2026-12-10_0300';
    $share = BACKUP_OFFICE_SHARE;
    $x = ufDisk('dead', function (string $root, string $server) use ($state, $share): void {
        $f = $p = [];
        for ($i = 1; $i <= 80; $i++) {
            $f[sprintf('film/m%02d', $i)] = str_repeat("film $i\n", 4000);
            $p[sprintf('backup/apps/a%02d/manifest.json', $i)] = str_repeat("{\"a\": $i}\n", 2000);
            $p[sprintf('backup/all/m%02d', $i)] = str_repeat("m $i\n", 2000);
        }
        ufState($root, 'Shares/zzfill', $state, 5, $server, $f, ['files' => 80, 'bytes' => 2300000]);
        ufState($root, "Shares/$share", $state, 5, $server, $p, ['unit' => ['kind' => 'share', 'name' => $share, 'place' => true], 'files' => 160, 'bytes' => 2000000]);
    });
    try {
        $live = $x['live'];
        $id = 'usb:' . UF_ID . ":s:$state";
        $top = "{$x['mp']}/Tower/Shares/zzfill/$state";
        $die = fn (string $dir): callable => function (array $s) use ($x, $dir): void {
            if ($s['do'] === 'copy') {
                exec('find ' . escapeshellarg($dir) . ' -printf "%s %T@ %l" >/dev/null');
                ufHalfRead("$dir/film");
                ufHalfRead("$dir/backup/all");
                file_get_contents("{$x['mp']}/" . TARGET_MARKER);
                ($x['die'])();
            }
        };
        $log = fn (array $j): string => (string) @file_get_contents(rsDir($j['id']) . '/log.txt') . json_encode($j['steps']);
        $c = $x['w']['ctx'];
        $whole = fn (string $s): array => rsPlanFilesFor('/mnt/user/zzfill', $id, 'swap', false, $x['w']['owner'], $s, $c, null);

        // the whole share into the empty one
        $p = $x['plan']($whole, '20261214-200000');
        $j = ufRun($p, '20261214-200000-de01', $die($top));
        $n = count(glob("$live/film/*") ?: []);
        same('usb files disk dead: the whole share, half of it read when the disk stops answering - the copy failed, the share stays «not complete» (a listing and the marker still came from the cache)',
            ['failed', 'failed', 'copy_failed', true, 'zzfill'], [$j['result'], $j['steps'][1]['state'], $j['steps'][1]['note'] ?? null, $n > 0 && $n < 80, officeFillOpen((array) rsJournal($j['id']), false, [])['share'] ?? null], "$n files; " . $log($j));
        check('usb files disk dead: … and the log says why', str_contains($log($j), 'the USB disk does not answer any more'), $log($j));
        ($x['live_again'])();
        $p = $x['plan'](fn (string $s): array => rsPlanContinue(['id' => $j['id']], $s), '20261214-201000');
        $j = ufRun($p, '20261214-201000-de02');
        same('usb files disk dead: … the disk back: «Continue copying…» brings the rest', [[], 'ok', 80, str_repeat("film 80\n", 4000)], [$p['blockers'], $j['result'], count(glob("$live/film/*") ?: []), @file_get_contents("$live/film/m80")], $log($j));

        // a folder swapped in for today's
        exec('rm -rf ' . escapeshellarg("$live/film"));
        mkdir("$live/film");
        file_put_contents("$live/film/m01", 'of today');
        file_put_contents("$live/other", 'x');
        $p = $x['plan'](fn (string $s): array => rsPlanFilesFor('/mnt/user/zzfill', $id, 'swap', false, $x['w']['owner'], $s, $c, ['film']), '20261214-202000');
        same('usb files disk dead: a folder to be swapped in for today\'s - planned', [[], true], [$p['blockers'], in_array('aside', array_column($p['steps'], 'do'), true)], json_encode($p));
        $j = ufRun($p, '20261214-202000-de03', $die($top));
        same('usb files disk dead: … the copy failed, nothing swapped: today\'s folder is where it was', ['failed', 'copy_failed', 'of today', []],
            [$j['result'], $j['steps'][1]['note'] ?? null, @file_get_contents("$live/film/m01"), glob("$live/*aside*") ?: []], $log($j));
        ($x['live_again'])();

        // the backup place: not fetched, so not noted
        $p = $x['plan'](fn (string $s): array => rsfPlanPlace(['usb' => UF_ID], $s), '20261214-203000');
        $j = ufRun($p, '20261214-203000-de04', $die("{$x['mp']}/Tower/Shares/$share/$state"));
        same('usb files disk dead: the backup place half read - failed, not noted as his backup place', [[], 'failed', 'copy_failed', []], [$p['blockers'], $j['result'], $j['steps'][1]['note'] ?? null, rsTargetPlaces()], $log($j));
    } finally {
        ($x['stop'])();
    }
}

/**
 * Review F4, points 1 and 8: a disk that hangs - no error, no answer. The job's own look and a page's request give it up at a
 * limit (the reads are done apart); the browser and the plan say «does not answer», and the agent is free.
 */
function testUsbFilesRestoreDiskHangs(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'blkid')) !== '') {
        check("usb files disk hangs: not run here ($no)", true);
        return;
    }
    $state = '2026-12-10_0300';
    $x = ufDisk('hangs', function (string $root, string $server) use ($state): void {
        $f = ['a.txt' => 'a'];
        for ($i = 1; $i <= 1500; $i++) {
            $f['big/' . str_repeat('n', 120) . $i] = 'x';
            $f['deep/' . str_repeat('n', 120) . $i] = 'x';
        }
        ufState($root, 'Shares/zzfill', $state, 5, $server, $f, ['files' => 3001, 'bytes' => 3001]);
    });
    try {
        $top = "{$x['mp']}/Tower/Shares/zzfill/$state";
        rsfHold(UF_ID);
        same('usb files disk hangs: a disk that answers, a source on no such disk - fine', [true, true], [rsfAnswers([$top]), rsfAnswers(['/tmp'])]);
        rsfStateOpen(UF_ID, 'Shares/zzfill', $state);       // the records are read, as after «States…»; the folders not yet
        $GLOBALS['targetApart'] = true;
        $GLOBALS['targetApartWait'] = 2;
        // each on its own: how long it took, and what it said
        $ask = function (callable $f) use ($x): array {
            rsfReleaseAll();
            rsfHold(UF_ID);
            rsfStateOpen(UF_ID, 'Shares/zzfill', $state = '2026-12-10_0300');
            ($x['hang'])();
            $t = hrtime(true);
            // in a child: should it hang all the same, the test doesn't
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $r = $f($state);
                } catch (Problem $p) {
                    $r = $p->key;
                }
                file_put_contents("{$x['tmp']}/said", json_encode($r));
                posix_kill(getmypid(), 9);
            }
            while (($over = pcntl_waitpid($pid, $st, WNOHANG)) === 0 && hrtime(true) - $t < 20e9) {
                usleep(50000);
            }
            $s = (hrtime(true) - $t) / 1e9;
            $over === 0 && posix_kill($pid, 9);
            ($x['live_again'])();
            $over === 0 && pcntl_waitpid($pid, $st);
            $r = $over === 0 ? 'still waiting' : json_decode((string) @file_get_contents("{$x['tmp']}/said"), true);
            @unlink("{$x['tmp']}/said");
            return [$r, $s < 15];
        };
        $c = $x['w']['ctx'];
        $id = 'usb:' . UF_ID . ":s:$state";
        $said = [
            'the job\'s look' => $ask(fn () => rsfAnswers([$top])),
            'browsing a state' => $ask(fn () => rsfBrowse(['usb' => UF_ID, 'unit' => 'Shares/zzfill', 'ksnap' => $state], 'big', '', 0, false)['usb_no']['key'] ?? null),
            'a folder\'s browser' => $ask(fn () => rsfRead($top, fn () => rsBrowseList([['base' => 'usb', 'path' => "$top/big"]], '', 0))),
            'a pick\'s plan' => $ask(fn () => rsfPlanPick(['usb' => UF_ID, 'unit' => 'Shares/zzfill', 'ksnap' => $state], ['deep'], false, '20261214-200000', $c)['kind']),
            'a share\'s plan' => $ask(fn () => rsPlanFilesFor('/mnt/user/zzfill', $id, 'copy', false, $x['w']['owner'], '20261214-200000', $c, ['deep'])['kind']),
            'a pick of the share' => $ask(fn () => rsPlanPickFor('/mnt/user/zzfill', $x['w']['owner'], $id, ['deep'], 'copy', false, '20261214-200000', $c)['kind']),
            // round 4 (review Z1): opened anew (another reader's process) while the disk answers nothing - its marker not read, and so not noted as none
            'opening it anew' => $ask(function () use ($c, $x): string {
                targetMarkerWordWrite(UF_ID, 'other_server', 'Alt', $c);
                exec('dd if=' . escapeshellarg("{$x['mp']}/" . TARGET_MARKER) . ' iflag=nocache count=0 2>/dev/null');     // its marker read from the disk, not the cache
                unset($GLOBALS['rs']['files_held'], $GLOBALS['rs']['target_open']);
                rsfHold(UF_ID);
                return 'held';
            }),
        ];
        same('usb files disk hangs: the disk answers nothing - each gives up at the limit and says so', ['the job\'s look' => [false, true]] + array_fill_keys(array_keys($said), ['restore_files_silent', true]), $said);
        same('usb files disk hangs (round 4, review Z1): ... a marker not read is never noted as «no marker» - another server\'s mark still said on both desks',
            ['other_server', 'Alt'], [targetMarkerWord(UF_ID, $c)['whose'] ?? null, targetOtherMark(UF_ID, $c)]);
        unset($GLOBALS['targetApart'], $GLOBALS['targetApartWait']);
    } finally {
        unset($GLOBALS['targetApart'], $GLOBALS['targetApartWait']);
        ($x['stop'])();
    }
}

/**
 * Round 5 (review K2): a read/write mount left behind (an engine step killed) that someone outside the lock still stands on (a shell in
 * its folder). A reader that comes never detaches it lazily: it stays mounted - in /proc/mounts, said «being read» - and the reader says busy.
 */
function testUsbFilesRestoreHeldMount(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'blkid')) !== '') {
        check("usb files held mount: not run here ($no)", true);
        return;
    }
    $x = ufDisk('held', function (string $root, string $server): void {
        ufState($root, 'Shares/Fotos', '2026-12-01_0300', 1, $server, ['a.jpg' => 'a']);
    });
    $mp = (string) $x['mp'];
    $inMounts = fn (): bool => str_contains((string) file_get_contents('/proc/mounts'), " $mp ");
    $sh = null;
    try {
        $GLOBALS['rs']['target_keep'] = 0;
        $GLOBALS['rs']['target_backup_runs'] = false;
        $devp = (string) realpath("{$x['tmp']}/usb/uuid/" . trim((string) file_get_contents("{$x['tmp']}/uuid")));
        @mkdir($mp, 0700, true);
        $o = trim((string) shell_exec('mount -o rw,noatime ' . escapeshellarg($devp) . ' ' . escapeshellarg($mp) . ' 2>&1'));
        $sh = proc_open(['bash', '-c', 'cd ' . escapeshellarg($mp) . ' && exec sleep 600'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        usleep(300000);
        $before = [$inMounts(), targetMountIsReadOnly($mp, $GLOBALS['rs']['target_ctx']), $o];
        try {
            rsfLook((string) $x['key']);
            $said = 'read';
        } catch (Problem $p) {
            $said = $p->key;
        }
        rsfReleaseAll();
        same('usb files held mount (round 5, review K2): a read/write mount left behind, a shell standing in it - the reader says busy and leaves it mounted, never detached lazily',
            [[true, false, ''], 'restore_target_busy', true], [$before, $said, $inMounts()]);
    } finally {
        if (is_resource($sh)) {
            proc_terminate($sh, 9);
            proc_close($sh);
            usleep(500000);
        }
        $inMounts() && shell_exec('umount ' . escapeshellarg($mp) . ' 2>&1');
        ($x['stop'])();
    }
}

/**
 * Review F4, point 7: a file's capabilities (security.capability - a set-uid bit by another name) never come along, not from a
 * USB disk and not from a partner's copy; its other attributes do.
 */
function testUsbFilesRestoreCaps(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufcaps-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    if (posix_geteuid() !== 0 || !mkdir("$tmp/t", 0700, true) || !touch("$tmp/t/tool") || trim((string) shell_exec('setfattr -n security.capability -v 0x0100000280000000000000000000000000000000 ' . escapeshellarg("$tmp/t/tool") . ' 2>&1')) !== '') {
        check('usb files caps: no attributes to set here - not looked at', true);
        exec('rm -rf ' . escapeshellarg($tmp));
        return;
    }
    $w = ufWorld("$tmp/usb");
    try {
        $state = '2026-12-10_0300';
        $src = "$tmp/usb/disk/Tower/Shares/Fotos/$state";
        ufState("$tmp/usb/disk/Tower", 'Shares/Fotos', $state, 3, $w['server'], ['tool' => "#!/bin/sh\n", 'plain' => 'x']);
        $attrs = fn (string $f): array => preg_match_all('/^([a-z]+\.\S+?)=/m', (string) shell_exec('getfattr -h -m - -d -e hex ' . escapeshellarg($f) . ' 2>/dev/null'), $m) ? $m[1] : [];
        shell_exec('setfattr -n security.capability -v 0x0100000280000000000000000000000000000000 ' . escapeshellarg("$src/tool") . '; setfattr -n trusted.zz -v 1 ' . escapeshellarg("$src/tool"));
        same('usb files caps: on the disk the file has capabilities (and another attribute)', ['security.capability', 'trusted.zz'], $attrs("$src/tool"));
        [$mount] = rsfHold(UF_ID);
        $on = "$mount/Tower/Shares/Fotos/$state";
        mkdir("$tmp/pulled");
        exec('cp -a ' . escapeshellarg("$on/.") . ' ' . escapeshellarg("$tmp/pulled/"));
        $said = [];
        foreach (['a USB disk' => $on, 'a partner\'s copy' => "$tmp/pulled"] as $what => $from) {
            $to = "$tmp/to-" . count($said);
            exec('rsync -aHAX --numeric-ids ' . implode(' ', array_map('escapeshellarg', rsfForeignOpts([$from]))) . ' ' . escapeshellarg("$from/") . ' ' . escapeshellarg("$to/") . ' 2>&1', $o, $rc);
            $said[$what] = [$rc, $attrs("$to/tool"), @file_get_contents("$to/plain")];
        }
        same('usb files caps: copied with a stranger\'s options - the capabilities stay behind, the other attribute comes', array_fill_keys(array_keys($said), [0, ['trusted.zz'], 'x']), $said, implode("\n", $o ?? []));
    } finally {
        rsfReleaseAll();
        $w['stop']();
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/**
 * Review F4, point 2: a share's state holds no folder of an app or VM with a unit of its own. The plan names them with the
 * result's line - and when a folder around one is swapped in, where today's goes. An older state that still holds it: nothing said.
 */
function testUsbFilesRestoreUnits(): void
{
    if (posix_geteuid() !== 0) {
        check('usb files units: root only - not looked at here', true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-ufunits-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
    });
    $tmp = (string) realpath($tmp);
    $u = ufWorld("$tmp/usb");
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $me = $u['server'];
        $disk = "$tmp/usb/disk";
        [$old, $new] = ['2026-12-01_0300', '2026-12-10_0300'];
        ufState("$disk/Tower", 'Shares/zzfill', $old, 1, $me, ['immich/photo.jpg' => 'old', 'media/plex/db' => 'old', 'media/film' => 'f'], ['bytes' => 10]);
        ufState("$disk/Tower", 'Shares/zzfill', $new, 5, $me, ['notes/a' => 'a', 'media/film' => 'f'], ['bytes' => 2]);
        ufState("$disk/Tower", 'Apps/immich', $new, 5, $me, ['zzfill/immich/photo.jpg' => 'mine'], ['parts' => ['zzfill/immich', BACKUP_OFFICE_SHARE . '/backup/apps/immich']]);
        ufState("$disk/Tower", 'Apps/plex', $new, 5, $me, ['zzfill/media/plex/db' => 'db'], ['unit' => ['kind' => 'app', 'name' => 'Plex Server', 'place' => false], 'parts' => ['zzfill/media/plex']]);
        rsfLook(UF_ID);
        rsfReleaseAll();
        $live = $w['live'];
        $user = $w['user'];
        $c = $w['ctx'];
        $plan = function (string $state, string $mode, ?array $items, ?array $pick = null) use ($w, &$c): array {
            try {
                $id = 'usb:' . UF_ID . ":s:$state";
                return $pick !== null ? rsPlanPickFor('/mnt/user/zzfill', $w['owner'], $id, $pick, $mode, false, '20261214-210000', $c)
                    : rsPlanFilesFor('/mnt/user/zzfill', $id, $mode, false, $w['owner'], '20261214-210000', $c, $items);
            } finally {
                rsfReleaseAll();
            }
        };
        // what the plan says of them: [notes, lines of the result], by key
        $said = function (array $p): array {
            $of = fn (array $l): array => array_column(array_filter($l, fn ($n) => str_contains($n['key'], 'usb_units')), 'params', 'key');
            return [$of($p['notes']), $of($p['after'])];
        };
        // review M3: what the backup's rules left out - said when today's folder goes aside, with its place
        $rules = fn (array $p): array => [array_column(array_filter($p['notes'], fn ($n) => $n['key'] === 'note.usb_rules_aside'), 'params'),
            array_column(array_filter($p['after'], fn ($n) => $n['key'] === 'after.usb_rules_aside'), 'params')];
        $both = ['n' => 2, 'names' => 'zzfill/immich (immich), zzfill/media/plex (Plex Server)'];
        $p = $plan($new, 'swap', null);
        same('usb files units: … into the empty share nothing goes aside - nothing said of the rules (review M3)', [[], []], $rules($p));
        same('usb files units: the whole share into the empty share - the app folders that are not in it are named in the plan and with the result',
            [[], true, [['note.usb_units' => $both], ['after.usb_units' => $both]], true], [$p['blockers'], !empty($p['fill']), $said($p), array_column($p['notes'], 'warn', 'key')['note.usb_units'] ?? null], json_encode($p));
        same('usb files units: … an older state that still holds them - nothing to say', [[], []], $said($plan($old, 'swap', null)));
        $row = rsJournalRow(fillJournal($p, '20261214-210000-fe01'));
        check('usb files units: … the line is in the restore\'s row (the page shows it with the result)', in_array('after.usb_units', array_column($row['after'] ?? [], 'key'), true), json_encode($row));

        mkdir("$live/media/plex", 0755, true);
        file_put_contents("$live/media/plex/db", 'of today');
        mkdir("$live/immich");
        $plex = ['n' => 1, 'names' => 'zzfill/media/plex (Plex Server)'];
        $aside = ['n' => 1, 'paths' => rsBeside("$user/media", 'aside-20261214-210000') . '/plex'];
        $want = [['note.usb_units' => $plex, 'note.usb_units_aside' => $aside], ['after.usb_units' => $plex, 'after.usb_units_aside' => $aside]];
        $p = $plan($new, 'swap', ['media']);
        same('usb files units: a folder swapped in around an app\'s - that it is not in the state, and where today\'s will lie', [[], $want], [$p['blockers'], $said($p)], json_encode($p));
        $folder = ['n' => 1, 'paths' => rsBeside("$user/media", 'aside-20261214-210000')];
        same('usb files units: review M3 - a folder swapped in: what the backup\'s rules left out is not in the state, today\'s lies in the folder put aside - said in the plan and with the result; '
            . 'beside today\'s nothing goes aside: nothing to say', [[[$folder], [$folder]], [[], []]], [$rules($p), $rules($plan($new, 'copy', ['media']))], json_encode($p['notes']));
        same('usb files units: … the same from the browser\'s pick', $want, $said($plan($new, 'swap', null, ['media'])));
        same('usb files units: … beside today\'s: nothing goes aside, the app\'s folder is named', [['note.usb_units' => $plex], ['after.usb_units' => $plex]], $said($plan($new, 'copy', ['media'])));
        same('usb files units: a folder without any of them - nothing to say', [[], []], $said($plan($new, 'copy', ['notes'])));
        $p = $plan($new, 'swap', ['media']);
        $j = ufRun(rsPlanSeal(rsfPlanWrap($p), '20261214-210000'), '20261214-210000-fe02');
        same('usb files units: … and it is as said', ['ok', 'of today', false], [$j['result'], @file_get_contents($aside['paths'] . '/db'), file_exists("$live/media/plex")], json_encode($j['steps']));
    } finally {
        $u['stop']();
        $w['stop']();
    }
}

/**
 * A server without a files target and without one connected (F6: no switch any more): a disk of plain files plugged in is only
 * named - no row, no moment, no step added to a plan, nothing mounted before a click.
 */
function testUsbFilesRestoreOff(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufoff-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $w['server'], ['a.jpg' => 'a']);
        // even with a list of such a disk lying in the engine's state folder (left by a tester's build)
        @mkdir("$tmp/state/target-" . UF_ID, 0700, true);
        file_put_contents("$tmp/state/target-" . UF_ID . '/states.json', json_encode(['v' => 1, 'id' => UF_ID, 'fs_uuid' => UF_UUID, 'folder' => 'Tower', 'units' => []]));
        $before = [$w['tree']("$tmp/disk"), $w['tree']("$tmp/server")];
        rstLook();
        $st = rstState(['enabled' => false], rsEngine([]), []);
        same('usb files off: his look names the plugged disk of plain files (found, mode files) - and that is all: no row, no note of it',
            [[], ['files'], []], [$st['rows'], array_column($st['found'], 'mode'), rsfConnections()]);
        $w['log']();
        $try = $w['try'];
        same('usb files off: no moment, no list of a disk that is nobody\'s - nothing mounted, nothing written',
            [[], 'target_unknown', 'target_unknown', 'target_unknown', [], false],
            [rsFilesStates('/mnt/user/Fotos', null, ['fs' => []]), $try(fn () => rsfStates(['target' => UF_ID])), $try(fn () => rsfStates(['target' => 'ro-' . UF_ID, 'read' => true])),
             $try(fn () => rsfPlanPlace(['usb' => UF_ID], '20261214-180000')), $w['log'](), file_exists(rsfFile())]);
        $plan = ['kind' => 'files', 'steps' => [['do' => 'stop', 'containers' => ['a']], ['do' => 'copy', 'from' => '/mnt/cache/x', 'sources' => ['/mnt/cache/x'], 'to' => '/mnt/user/y']], 'blockers' => [], 'notes' => [], 'target' => []];
        same('usb files off: a plan that reads no such disk is left exactly as it is', $plan, rsfPlanWrap($plan));
        same('usb files off: the disk and the server untouched', $before, [$w['tree']("$tmp/disk"), $w['tree']("$tmp/server")]);
    } finally {
        $w['stop']();
    }
}

/**
 * A foreign or new server (F4 point 4, and the browsing of point 3): the disk connected, any unit browsed - a share this
 * server doesn't have, a link shown and never followed -, a pick into the restore folder, and the backup place fetched by an
 * ordinary copy step and noted: from then on his backup place. Nothing written to the disk or to targets.ini.
 */
function testUsbFilesRestorePlace(): void
{
    if (posix_geteuid() !== 0) {
        check('usb files place: root only - not looked at here', true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-ufplace-' . getmypid();
    $share = BACKUP_OFFICE_SHARE;
    $cfg = ['zzfill' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel'], $share => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']];
    $w = fillServer($tmp, function (string $s): void {
    }, ['cfg' => $cfg, 'shares_ini' => ['zzfill' => ['exclusive' => 'yes'], $share => ['exclusive' => 'yes']]]);
    $tmp = (string) realpath($tmp);
    mkdir("$tmp/mnt/hazel/$share", 0777);
    symlink("$tmp/mnt/hazel/$share", "$tmp/mnt/user/$share");
    $u = ufWorld("$tmp/usb", false);
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $GLOBALS['rs']['ctx'] = ['now' => []] + $w['ctx'];
        $GLOBALS['rs']['settings'] = [];
        $old = $u['server'];
        $disk = "$tmp/usb/disk";
        $key = 'ro-' . UF_ID;
        $state = '2026-12-10_0300';
        ufState("$disk/Tower", "Shares/$share", $state, 2, $old, ['backup/server/run.json' => '{"run":"20261210-0300"}', 'backup/apps/notes/manifest.json' => '{}', 'backup/flash/flash.tar.gz' => 'the flash'],
            ['unit' => ['kind' => 'share', 'name' => $share, 'place' => true], 'bytes' => 60]);
        ufState("$disk/Tower", 'Shares/Fotos', $state, 2, $old, ['a.jpg' => 'a from the old server', 'album/b.jpg' => 'b']);
        symlink('/etc', "$disk/Tower/Shares/Fotos/$state/evil");
        ufState("$disk/Tower", 'Flash', $state, 2, $old, ['config/ident.cfg' => 'NAME="OldBox"']);
        rsfConnect(['disk' => UF_UUID]);
        $before = [$u['tree']($disk), $u['tree']("$tmp/usb/server"), (string) file_get_contents("$tmp/usb/targets.ini")];
        $u['log']();

        // browsing a share this server doesn't have, and the flash
        $b = rsfBrowse(['usb' => $key, 'unit' => 'Shares/Fotos', 'ksnap' => $state], '', '', 0, false);
        same('usb files place: a share this server doesn\'t have, browsed - its entries, a link shown as a link; the disk let go',
            [true, ['album' => 'd', 'a.jpg' => 'f', 'evil' => 'l'], '/etc', null, null], [$b['here'], array_column($b['entries'], 'type', 'name'), array_column($b['entries'], 'link', 'name')['evil'] ?? null, $b['usb_no'], $u['mounted']()]);
        $l = rsfBrowse(['usb' => $key, 'unit' => 'Shares/Fotos', 'ksnap' => $state], 'evil/ssh', '', 0, false);
        same('usb files place: … and never followed', [false, true, []], [$l['here'], $l['link'], $l['entries']]);
        same('usb files place: the flash by browsing', ['config'], array_column(rsfBrowse(['usb' => $key, 'unit' => 'Flash', 'ksnap' => $state], '', '', 0, false)['entries'], 'name'));
        same('usb files place: a unit or state that is none - not as listed', ['restore_files_state', 'restore_files_state'],
            [rsfBrowse(['usb' => $key, 'unit' => 'Shares/..', 'ksnap' => $state], '', '', 0, false)['usb_no']['key'] ?? null, rsfBrowse(['usb' => $key, 'unit' => 'Shares/Fotos', 'ksnap' => '2026-12-11_0300'], '', '', 0, false)['usb_no']['key'] ?? null]);

        // a pick: into the restore folder only
        $c = $GLOBALS['rs']['ctx'];
        $pick = function (array $items) use ($key, $state, &$c): array {
            try {
                return rsPlanSeal(rsfPlanWrap(rsfPlanPick(['usb' => $key, 'unit' => 'Shares/Fotos', 'ksnap' => $state], $items, false, '20261214-180000', $c)), '20261214-180000');
            } finally {
                rsfReleaseAll();
            }
        };
        $p = $pick(['a.jpg', 'album']);
        $folder = "{$w['ctx']['user']}/$share/" . RS_PICK_DIR . "/Fotos-$state-20261214-180000";
        same('usb files place: a pick - only into the restore folder, the disk\'s own steps around the copies', [[], ['files_open', 'copy', 'copy', 'files_close'], ["$folder/a.jpg", "$folder/album"], ['folder']],
            [$p['blockers'], array_column($p['steps'], 'do'), array_values(array_filter(array_column($p['steps'], 'to'))), $p['options']['way'] ?? null], json_encode($p));
        // round 4 (tester N4): a state whose source was read a few minutes after its run began - the folder named by the time the page shows
        $recf = "$disk/Tower/Shares/Fotos/.uso/$state.json";
        $was = (string) file_get_contents($recf);
        file_put_contents($recf, json_encode(['source_time' => (int) strtotime('2026-12-10 03:04')] + (array) json_decode($was, true)) . "\n");
        $n4 = $pick(['a.jpg'])['options']['folder'] ?? null;
        file_put_contents($recf, $was);
        same('usb files place (round 4, tester N4): a pick\'s folder carries the state\'s time as shown (its source read at 03:04), not its folder\'s name (03:00)',
            "{$w['ctx']['user']}/$share/" . RS_PICK_DIR . '/Fotos-2026-12-10_0304-20261214-180000', $n4);
        same('usb files place: a pick through the link, a pick of what isn\'t there - refused', [['restore_browse_link'], ['restore_not_in_snapshot']],
            [array_column($pick(['evil/passwd'])['blockers'], 'key'), array_column($pick(['none.jpg'])['blockers'], 'key')]);
        $j = ufRun($p, '20261214-180000-f411');
        same('usb files place: the pick\'s job - the files are in the restore folder', ['a from the old server', 'b'], [@file_get_contents("$folder/a.jpg"), @file_get_contents("$folder/album/b.jpg")],
            (string) @file_get_contents(rsDir($j['id']) . '/log.txt') . json_encode($j['steps']));

        // the backup place: one ordinary copy, then noted
        $place = function () use ($key): array {
            try {
                return rsPlanSeal(rsfPlanWrap(rsfPlanPlace(['usb' => $key], '20261214-181000')), '20261214-181000');
            } finally {
                rsfReleaseAll();
            }
        };
        $p = $place();
        $host = "{$w['ctx']['user']}/$share/restore/" . UF_ID . '-place-20261214-181000';
        same('usb files place: «Fetch the backup place…» - the newest state of the place\'s share, one copy into the restore folder, then noted',
            [[], ['files_open', 'copy', 'files_place', 'files_close'], $host, 'files@' . $old, true, 60], [$p['blockers'], array_column($p['steps'], 'do'), $p['steps'][1]['to'] ?? null, $p['target']['from'] ?? null,
             $p['steps'][1]['foreign'] ?? null, $p['sizes']['need'] ?? null], json_encode($p));
        same('usb files place: before the job nothing is his backup place', [], rsTargetPlaces());
        $j = ufRun($p, '20261214-181000-f412');
        $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
        $got = rsTargetPlaces()[0] ?? [];
        same('usb files place: … whose it was, by the server\'s name', [true, $got['server'] ?? null], [($got['server'] ?? '') !== '', rsfConnections()[substr($key, 3)]['server_name'] ?? null], json_encode($got));
        same('usb files place: the job - copied and noted: his backup place from this disk, read as another server\'s word',
            [['ok', 'ok', 'ok', 'ok'], "$host/" . BACKUP_DESK_DIR, $key, 'files@' . $old, '{"run":"20261210-0300"}', true],
            [array_column($j['steps'], 'state'), $got['path'] ?? null, $got['target'] ?? null, $got['from'] ?? null, @file_get_contents("$host/" . BACKUP_DESK_DIR . '/server/run.json'), rsForeignPath("$host/" . BACKUP_DESK_DIR . '/apps/notes/manifest.json')], $log . json_encode($j['steps']));
        same('usb files place: the flash archive lies in it as a file', 'the flash', @file_get_contents("$host/" . BACKUP_DESK_DIR . '/flash/flash.tar.gz'));
        same('usb files place: a disk without a place - said', ['restore_files_no_place'], (function () use ($key, $disk, $share, $place): array {
            exec('rm -rf ' . escapeshellarg("$disk/Tower/Shares/$share"));
            rsfLook($key);
            rsfReleaseAll();
            return array_column($place()['blockers'], 'key');
        })());
        same('usb files place: all of it wrote nothing to targets.ini or the server beside the share, and (but for the folder taken away by the test) nothing to the disk; the disk is let go',
            [$before[1], $before[2], null], [$u['tree']("$tmp/usb/server"), (string) file_get_contents("$tmp/usb/targets.ini"), $u['mounted']()]);
    } finally {
        unset($GLOBALS['rs']['ctx'], $GLOBALS['rs']['settings']);
        $u['stop']();
        $w['stop']();
    }
}

/**
 * «Take this disk over…» for a disk of plain files: only with its question answered. Replacement: the folder goes on and
 * the old server's id is in the marker as heir_of - its states are this server's from then on. Another server: a folder of
 * its own beside, the old one untouched. Without an answer, or without the tick: nothing written anywhere.
 */
function testUsbFilesRestoreAdopt(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufadopt-' . getmypid();
    foreach (['replace', 'beside'] as $how) {
        exec('rm -rf ' . escapeshellarg($tmp));
        $w = ufWorld($tmp, false);
        $writer = $GLOBALS['backupFilesWriter'] ?? null;
        $GLOBALS['backupFilesWriter'] = true;
        try {
            $old = $w['server'];
            $me = (string) targetServerId($w['ctx']);
            ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $old, ['a.jpg' => 'a']);
            rsfConnect(['disk' => UF_UUID]);
            rstLook();
            $before = [$w['tree']("$tmp/disk"), (string) file_get_contents("$tmp/targets.ini")];
            $w['log']();
            $try = $w['try'];
            same("usb files adopt, $how: without the tick, without an answer to the question, with another answer - nothing written anywhere, nothing mounted",
                ['restore_target_adopt_confirm', 'missing_field', 'restore_files_adopt_how', $before, []],
                [$try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => false, 'how' => $how])), $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true])),
                 $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'both'])), [$w['tree']("$tmp/disk"), (string) file_get_contents("$tmp/targets.ini")], $w['log']()]);
            $fotos = $w['tree']("$tmp/disk/Tower");
            $r = rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => $how, 'name' => 'USB Keller']);
            $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
            $t = backupReadTargets("$tmp/targets.ini")[UF_ID] ?? [];
            $folder = $how === 'replace' ? 'Tower' : (targetFolderName(hostname()) === 'Tower' ? 'Tower-' . substr($me, 0, 4) : targetFolderName(hostname()));
            same("usb files adopt, $how: this server's target now - targets.ini and the marker name it, the folder " . ($how === 'replace' ? 'goes on with the old server as heir_of' : 'is its own, no heir'),
                [true, 'files', UF_UUID, $folder, 'USB Keller', $me, $folder, $how === 'replace' ? [$old] : null, str_repeat('a1', 8)],
                [$t['ok'] ?? null, $t['mode'] ?? null, $t['fs_uuid'] ?? null, $t['folder'] ?? null, $t['name'] ?? null, $m['server_id'] ?? null, $m['folder'] ?? null, $m['heir_of'] ?? null, $m['disk_id'] ?? null], json_encode([$r, $m, $t]));
            $known = rsfListShort(rsfList(rsfCtx(UF_ID)));
            same("usb files adopt, $how: mounted read/write for the marker alone, written out and let go - then read at once, read-only (review K1: never an empty «States…» "
                . "right after the take-over); his read-only connection and his «found» of it are gone; the old folder is as it was; the marker keeps the name it has here (review K3)",
                [['mount ' . TARGET_MOUNT_OPTS, 'sync', 'umount', 'mount ' . TARGET_MOUNT_OPTS . ',ro', 'umount'], null, [], [], $fotos, $how === 'replace' ? 1 : 0, 'USB Keller'],
                [$w['log'](), $w['mounted'](), rsfConnections(), rstRead()['found'], $w['tree']("$tmp/disk/Tower"), $known['states'] ?? null, $m['target_name'] ?? null]);
            $list = rsfLook(UF_ID);
            rsfReleaseAll();
            same("usb files adopt, $how: read as this server's own disk - " . ($how === 'replace' ? 'the old server\'s states are its own now' : 'nothing in its own folder yet, the old one\'s states are not its'),
                $how === 'replace' ? [['Shares/Fotos'], [1]] : [[], []], [array_column($list['units'], 'dir'), array_map(fn ($x) => count($x['states']), $list['units'])], json_encode($list));
            same("usb files adopt, $how: a second take-over - it is this server's already", 'restore_target_own', $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => $how])));
            // its marker names another server since: that one took it over - or this server got a new USB stick, which looks the same (review
            // M1): said as both, never «another disk with the same id» (review F4, point 4). Not connected beside itself; read where it is listed
            // (read-only, as that server's); taken back only as this server's own (testUsbFilesRestoreNewStick)
            $m['server_id'] = str_repeat('e', 16);
            $m['server_name'] = 'NewBox';
            file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m));
            $list = $w['try'](fn () => rsfLook(UF_ID));
            rsfReleaseAll();
            same("usb files adopt, $how: its marker names another server since - not connected beside itself, read where it is listed, taken over only as this server's own",
                [['restore_files_taken', 'NewBox'], $how === 'replace' ? [1] : [], 'NewBox', 'restore_files_own_beside'],
                [(function () { try { return rsfConnect(['disk' => UF_UUID]); } catch (Problem $p) { return [$p->key, $p->params['server'] ?? null]; } })(),
                 is_array($list) ? array_map(fn ($x) => count($x['states']), $list['units']) : $list, rsfOther(rsfCtx(UF_ID)),
                 $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'beside']))]);
            // review F3/W2: … taken over there «beside», into a folder of its own: neither read nor taken over here - said so, no promise of
            // either (the way out: removing the target); his reading noted it as another target's mark, no «another server's» hint
            $m['folder'] = 'NewBox';
            file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m));
            same("usb files adopt, $how: taken over by another server beside, in a folder of its own - not read here, not connected, not taken over: said as that",
                ['restore_files_marker', ['restore_files_taken_beside', 'NewBox'], 'restore_files_taken_beside', 'restore_files_taken_beside', null],
                [$try(fn () => rsfLook(UF_ID)), (function () { try { return rsfConnect(['disk' => UF_UUID]); } catch (Problem $p) { return [$p->key, $p->params['server'] ?? null]; } })(),
                 $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'replace'])), $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'beside'])),
                 rsfOther(rsfCtx(UF_ID))]);
        } finally {
            $GLOBALS['backupFilesWriter'] = $writer;
            if ($writer === null) {
                unset($GLOBALS['backupFilesWriter']);
            }
            $w['stop']();
        }
    }
    // review F4, point 3: «another server» on a disk where a folder of this server's name is somebody's already (a third
    // server's): never into it - the name with this server's id, and refused when that is taken too. An empty one is free
    $mine = targetFolderName(hostname());
    $alone = ['Shares/Docs/2026-12-01_0300/d.txt' => 'a third server\'s'];
    foreach (['a third server\'s folder' => [[$mine], "$mine-%s"], 'both names taken' => [[$mine, "$mine-%s"], null], 'an empty folder' => [[], $mine]] as $what => [$taken, $want]) {
        exec('rm -rf ' . escapeshellarg($tmp));
        $w = ufWorld($tmp, false);
        $writer = $GLOBALS['backupFilesWriter'] ?? null;
        $GLOBALS['backupFilesWriter'] = true;
        try {
            $hex = substr((string) targetServerId($w['ctx']), 0, 4);
            $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
            rename("$tmp/disk/Tower", "$tmp/disk/OldBox");                 // the last writer's folder: none of these names
            file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(['folder' => 'OldBox'] + $m));
            @mkdir("$tmp/disk/$mine");
            foreach ($taken as $f) {
                foreach ($alone as $rel => $text) {
                    @mkdir(dirname("$tmp/disk/" . sprintf($f, $hex) . "/$rel"), 0755, true);
                    file_put_contents("$tmp/disk/" . sprintf($f, $hex) . "/$rel", $text);
                }
            }
            rstLook();
            $before = [$w['tree']("$tmp/disk"), (string) file_get_contents("$tmp/targets.ini")];
            $r = $w['try'](fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'beside', 'name' => 'USB Keller']));
            $folder = backupReadTargets("$tmp/targets.ini")[UF_ID]['folder'] ?? null;
            if ($want === null) {
                same("usb files adopt, beside: $what - refused, nothing written, the disk let go", ['restore_files_beside_taken', $before, null], [$r, [$w['tree']("$tmp/disk"), (string) file_get_contents("$tmp/targets.ini")], $w['mounted']()]);
            } else {
                same("usb files adopt, beside: $what - this server's folder", sprintf($want, $hex), $folder, json_encode($r));
            }
        } finally {
            $GLOBALS['backupFilesWriter'] = $writer;
            if ($writer === null) {
                unset($GLOBALS['backupFilesWriter']);
            }
            $w['stop']();
        }
    }
    // point 10: more than 16 servers one after the other - the marker keeps the last ones, the one replaced now among them
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    $writer = $GLOBALS['backupFilesWriter'] ?? null;
    $GLOBALS['backupFilesWriter'] = true;
    try {
        $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
        $heirs = array_map(fn ($i) => str_pad((string) $i, 16, '0', STR_PAD_LEFT), range(1, 16));
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m + ['heir_of' => $heirs]));
        rstLook();
        rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'replace', 'name' => 'USB Keller']);
        $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
        same('usb files adopt, replace: the seventeenth server - the marker keeps the last 16 it replaces, the newest among them', array_merge(array_slice($heirs, 1), [$w['server']]), $m['heir_of'] ?? null);
    } finally {
        $GLOBALS['backupFilesWriter'] = $writer;
        if ($writer === null) {
            unset($GLOBALS['backupFilesWriter']);
        }
        $w['stop']();
    }
}

/**
 * 2.0.4 (review S2): a disk taken up again keeps the retention it had - its section left targets.ini with the target, the default would
 * have counted, and the next run deletes before it copies. Not known here: nothing is deleted until the user says it
 */
function testUsbFilesRestoreKeep(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufkeep-' . getmypid();
    $states = fn (array $more = []): string => (string) json_encode($more + ['v' => 1, 'id' => UF_ID, 'fs_uuid' => UF_UUID, 'folder' => 'Tower', 'keep' => '30 12 24', 'keep_vms' => 5, 'units' => []]);
    // the disk's token as this server's last run there noted it (session.json); another one on the disk: somebody else wrote there since
    $ours = str_repeat('b2', 8);
    $session = ['session.json' => (string) json_encode(['v' => 1, 'fs_uuid' => UF_UUID, 'run' => 'r', 'open' => false, 'unclean' => [], 'disks' => [str_repeat('a1', 8) => ['run' => 'r', 'open' => false, 'unclean' => [], 'tokens' => [$ours], 'seen' => 1]]])];
    $known = ['states.json' => $states(), 'removed.json' => $states()];
    // what lies in state/target-<id>, whose mark, the answer => [keep, keep_vms, asked, the found row's keep], the token on the disk
    $cases = [
        'N1: this server\'s mark, but another server wrote there meanwhile' => [$known, true, 'replace', [null, null, true, null], str_repeat('c3', 8)],
        'N1: another server took it over and kept its states longer - this one takes it back' => [$known, false, 'replace', [null, null, true, null], str_repeat('c3', 8)],
        'N1: another server took it over and has not written yet - its word all the same' => [$known, false, 'replace', [null, null, true, null]],
        'N1: no note of who wrote there last' => [['session.json' => '{}'] + $known, true, 'replace', [null, null, true, null]],
        'its last run here' => [['states.json' => $states()], true, 'replace', ['30 12 24', '5', false, [30, 12, 24, 5]]],
        'the numbers changed after that run: as they were when it was removed' => [['states.json' => $states(), 'removed.json' => $states(['keep' => '60 0 0', 'keep_vms' => 9])], true, 'replace', ['60 0 0', '9', false, [60, 0, 0, 9]]],
        'another disk\'s list under the same id' => [['states.json' => $states(['fs_uuid' => 'bbbb-9999'])], true, 'replace', [null, null, true, null]],
        'a list of another shape' => [['states.json' => $states(['keep' => '0 0 0'])], true, 'replace', [null, null, true, null]],
        'taken over before and never said' => [['states.json' => $states(['keep' => '7 4 6', 'keep_vms' => 2]), 'keep-ask.json' => (string) json_encode(['v' => 1, 'id' => UF_ID, 'fs_uuid' => UF_UUID, 'time' => 1])], true, 'replace', [null, null, true, null]],
        'nothing known' => [[], true, 'replace', [null, null, true, null]],
        'another server\'s, replaced' => [[], false, 'replace', [null, null, true, null]],
        'another server\'s, beside it (a new folder)' => [[], false, 'beside', [null, null, false, null]],
    ];
    $base = $tmp;
    foreach ($cases as $what => $case) {
        [$files, $mine, $how, $want] = $case;
        $tmp = $base . '-' . substr(md5($what), 0, 6);           // a folder of its own each: PHP keeps the paths it resolved for two minutes
        exec('rm -rf ' . escapeshellarg($tmp));
        $w = ufWorld($tmp, false);
        $had = array_intersect_key($GLOBALS, array_flip(['backupFilesWriter', 'formatCtx', 'formatDir']));
        $GLOBALS['backupFilesWriter'] = true;
        try {
            $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
            file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(['token' => $case[4] ?? $ours] + ($mine ? ['server_id' => (string) targetServerId($w['ctx'])] : []) + $m));
            @mkdir("$tmp/state/target-" . UF_ID, 0700, true);
            foreach ($files + $session as $f => $text) {
                file_put_contents("$tmp/state/target-" . UF_ID . "/$f", $text);
            }
            rstLook();
            $found = rstRead()['found'][0]['keep'] ?? null;
            $r = $w['try'](fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => $how, 'name' => 'USB Keller']));
            $t = backupReadTargets("$tmp/targets.ini")[UF_ID] ?? [];
            same("usb files keep: $what - the retention it has now, whether it is asked first, what the dialog says before", $want,
                [$t['keep'] ?? null, $t['keep_vms'] ?? null, backupTargetKeepAsked(UF_ID, UF_UUID, $w['ctx']), $found], json_encode([$r, $t]));
            if ($want[2]) {
                $row = backupTargetFiles(UF_ID, $t, null, $w['ctx']);
                $GLOBALS['formatCtx'] = $w['ctx'] + ['targets_file' => "$tmp/targets.ini"];
                $GLOBALS['formatDir'] = "$tmp/journal";
                $said = $w['try'](fn () => backupTargetKeep(['id' => UF_ID, 'days' => 14, 'weeks' => 2, 'months' => 0, 'vms' => 3]));
                $now = backupReadTargets("$tmp/targets.ini")[UF_ID] ?? [];
                same("usb files keep: $what - his page asks; said there, it counts and the question is gone", [true, true, '14 2 0', '3', false],
                    [$row['keep_ask'], is_array($said), $now['keep'] ?? null, $now['keep_vms'] ?? null, backupTargetFiles(UF_ID, $now, null, $w['ctx'])['keep_ask']], json_encode($said));
            }
        } finally {
            foreach (['backupFilesWriter', 'formatCtx', 'formatDir'] as $k) {
                unset($GLOBALS[$k]);
            }
            foreach ($had as $k => $v) {
                $GLOBALS[$k] = $v;
            }
            $w['stop']();
        }
    }
    // a target that never left targets.ini, its mark another server's: a new USB stick here - its numbers go on, nobody is asked; another
    // server had taken it over and written there - asked as well
    foreach (['a new USB stick here' => [$ours, false], 'another server had it and wrote there' => [str_repeat('c3', 8), true]] as $what => [$token, $asks]) {
        $tmp = $base . '-' . substr(md5($what), 0, 6);
        exec('rm -rf ' . escapeshellarg($tmp));
        $w = ufWorld($tmp);
        $writer = $GLOBALS['backupFilesWriter'] ?? null;
        $GLOBALS['backupFilesWriter'] = true;
        try {
            $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
            file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(['token' => $token, 'server_id' => str_repeat('f', 16), 'server_name' => 'OldBox'] + $m));
            @mkdir("$tmp/state/target-" . UF_ID, 0700, true);
            file_put_contents("$tmp/state/target-" . UF_ID . '/session.json', $session['session.json']);
            $r = $w['try'](fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'replace']));
            $t = backupReadTargets("$tmp/targets.ini")[UF_ID] ?? [];
            same("usb files keep: this server's own target taken back, $what - whether it is asked, its numbers as they were", [$asks, '7 4 6', $asks],
                [$r['keep_ask'] ?? null, $t['keep'] ?? null, backupTargetFiles(UF_ID, $t, null, $w['ctx'])['keep_ask'] ?? null], json_encode($r));
        } finally {
            $GLOBALS['backupFilesWriter'] = $writer;
            if ($writer === null) {
                unset($GLOBALS['backupFilesWriter']);
            }
            $w['stop']();
        }
    }
    $tmp = $base;
    // taken out of the targets: the retention is noted beside its states; a second question about nothing never
    $ctx = ['state' => "$tmp/state"];
    exec('rm -rf ' . escapeshellarg($tmp));
    mkdir("$tmp/state/target-" . UF_ID, 0700, true);
    file_put_contents("$tmp/state/target-" . UF_ID . '/session.json', $session['session.json']);
    $keepWas = fn (string $uuid, string $folder = 'Tower') => backupTargetKeepWas(['id' => UF_ID, 'folder' => $folder, 'disk_id' => str_repeat('a1', 8), 'token' => $ours], 'mine', $uuid, $ctx);
    $t = ['mode' => 'files', 'fs_uuid' => UF_UUID, 'folder' => 'Tower', 'keep' => '30 12 24', 'keep_vms' => '5'];
    backupTargetKeepNote(UF_ID, $t, $ctx);
    same('usb files keep: noted when the target is removed, the default as its numbers too; for this disk and folder alone', [['keep' => '30 12 24', 'keep_vms' => '5'], null, null, ['keep' => TARGET_KEEP, 'keep_vms' => (string) TARGET_KEEP_VMS]],
        [$keepWas(strtoupper(UF_UUID)), $keepWas('bbbb-9999'), $keepWas(UF_UUID, 'Other'),
         (function () use ($t, $ctx, $keepWas) { backupTargetKeepNote(UF_ID, array_diff_key($t, ['keep' => 1, 'keep_vms' => 1]), $ctx); return $keepWas(UF_UUID); })()]);
    exec('rm -rf ' . escapeshellarg($tmp));
    check('usb files keep: … by the removing itself, before the section goes', (bool) preg_match('/backupTargetKeepNote\(\$id, \$t, \$ctx\);[^\n]*\n\s*if \(!backupTargetDrop\(/', (string) file_get_contents(OFFICE_DIR . '/agent/desks/backup-format.php')));
    // the words: no promise beyond what holds
    foreach (['en' => 'all states stay', 'de' => 'alle Stände bleiben', 'it' => 'tutti gli stati restano', 'fr' => 'tous les états restent', 'es' => 'todos los estados se quedan'] as $l => $never) {
        $j = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/restore/lang/$l.json"), true);
        check("usb files keep: the dialog names the retention, or that nothing goes until it is said ($l)", !str_contains((string) $j['uf.adopt_back_text'], $never) && isset($j['uf.adopt_keep'], $j['uf.adopt_keep_ask'], $j['uf.adopted_ask'])
            && !array_filter(['{days}', '{weeks}', '{months}', '{vms}'], fn ($x) => !str_contains($j['uf.adopt_keep'], $x)));
    }
    // N4: nothing is deleted, so the disk fills up - said in the dialog, whichever way it comes over, and in the target's row
    foreach (['en' => 'fills up with every backup', 'de' => 'mit jedem Backup', 'it' => 'a ogni backup', 'fr' => 'à chaque sauvegarde', 'es' => 'con cada copia'] as $l => $fills) {
        $j = langFile(OFFICE_WEB . "/desks/restore/lang/$l.json") + langFile(OFFICE_WEB . "/desks/backup/lang/$l.json");
        same("usb files keep: … and that the disk fills up until then ($l)", [], array_values(array_filter(['uf.adopt_keep_ask', 'uf.adopt_replace_hint', 'uf.adopt_own_keep', 'targets.keep_ask'], fn ($k) => !str_contains((string) ($j[$k] ?? ''), $fills))));
    }
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js');
    check('usb files keep: … the own target with another server\'s mark too', str_contains($js, "if (f.own) body.appendChild(el('p', '', T('uf.adopt_own_keep')));"));
    check('usb files keep: … before the click', strpos($js, "T('uf.adopt_keep'") > 0 && strpos($js, "T('uf.adopt_keep'") < strpos($js, '`${ID}.files_adopt`'));
}

/**
 * Review M1: the flash stick died and the data folder stayed - this server's id is a new one, and its own disk's marker names
 * the old one. Read where it is listed, read-only as the old server's, nothing written; said as both causes; taken over only on
 * the user's word and only as a replacement: the marker gets the new id with the old one as heir_of, targets.ini stays as it
 * is, and the old states are this server's again (the engine's side: testUsbWriteNewStick).
 */
function testUsbFilesRestoreNewStick(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufstick-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp);
    $writer = $GLOBALS['backupFilesWriter'] ?? null;
    $GLOBALS['backupFilesWriter'] = true;
    try {
        $old = $w['server'];
        $try = $w['try'];
        $mark = "$tmp/disk/" . TARGET_MARKER;
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $old, ['a.jpg' => 'a']);
        $try(fn () => rsfLook(UF_ID));
        same('usb files new stick: before - this server\'s own disk, nothing said', [null, null], [rsfOther(rsfCtx(UF_ID)), rsfStates(['target' => UF_ID])['other']]);
        file_put_contents("$tmp/var.ini", "regGUID=\"9999-8888-abcd-0123456789AB\"\n");             // the new stick
        $me = (string) targetServerId($w['ctx']);
        $before = [(string) file_get_contents($mark), (string) file_get_contents("$tmp/targets.ini"), $w['tree']("$tmp/disk")];
        $w['log']();
        $list = rsfLook(UF_ID);
        $mounted = $w['mounted']();
        rsfReleaseAll();
        $rows = array_column(rsfRows(), 'other', 'key');
        same('usb files new stick: read where it is listed, read-only as the old server\'s disk - its states there, nothing written; the page says it (the marker\'s name)',
            [true, TARGET_MOUNT_OPTS . ',ro', ['mount ' . TARGET_MOUNT_OPTS . ',ro', 'umount'], ['Shares/Fotos'], [1], 'Tower', 'Tower', $before],
            [$me !== $old, $mounted, $w['log'](), array_column($list['units'], 'dir'), array_map(fn ($x) => count($x['states']), $list['units']), rsfOther(rsfCtx(UF_ID)), $rows[UF_ID] ?? null,
             [(string) file_get_contents($mark), (string) file_get_contents("$tmp/targets.ini"), $w['tree']("$tmp/disk")]]);
        // review F4: what the last reading of its marker said counts on both desks until the marker is read again - a later run that never got
        // to it (not plugged in, busy) leaves it; a mark naming no server: said, unnamed; a reading that found this server's mark ends it
        @mkdir("$tmp/state/target-" . UF_ID, 0700, true);
        $result = fn (?string $why, string $res, int $at = 60) => file_put_contents("$tmp/state/target-" . UF_ID . '/result.json',
            json_encode(['v' => 1, 'id' => UF_ID, 'result' => $res, 'why' => $why, 'finished' => time() + $at]));
        $word = "$tmp/state/target-" . UF_ID . '/marker.json';
        $bk = fn () => ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini"] + $w['ctx']), 'id', 'other');
        $result('absent', 'skipped');
        $a = [rsfOther(rsfCtx(UF_ID)), $bk()];
        $result('busy', 'skipped', 120);
        $b = [rsfOther(rsfCtx(UF_ID)), $bk()];
        $noted = (string) file_get_contents($word);
        targetMarkerWordWrite(UF_ID, 'other_server', '', $w['ctx']);
        $c = [rsfOther(rsfCtx(UF_ID)), $bk()];
        targetMarkerWordWrite(UF_ID, 'mine', '', $w['ctx']);
        $d = [rsfOther(rsfCtx(UF_ID)), $bk()];
        file_put_contents($word, $noted);
        file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");          // read under another id of this server: not said
        $e = [rsfOther(rsfCtx(UF_ID)), $bk()];
        file_put_contents("$tmp/var.ini", "regGUID=\"9999-8888-abcd-0123456789AB\"\n");
        same('usb files new stick: the last reading of its mark counts on both desks - a run without the disk or a busy one leaves it, unnamed said unnamed, this server\'s mark read ends it, a reading under another id of this server says nothing',
            [['Tower', 'Tower'], ['Tower', 'Tower'], ['', ''], [null, null], [null, null], ['v', 'id', 'whose', 'server_id', 'name', 'time']],
            [$a, $b, $c, $d, $e, array_keys((array) json_decode($noted, true))], $noted);
        // … before that note was kept (an engine and agent before 2.99.6): the engine's word, when later than his look - a copy made there:
        // nothing to say any more; «another server's»: said
        unlink($word);
        $result(null, 'ok');
        $a = rsfOther(rsfCtx(UF_ID));
        $result('other_server', 'skipped');
        $b = [rsfOther(rsfCtx(UF_ID)), $bk()];
        unlink(rsfListFile(UF_ID));
        $c = rsfOther(rsfCtx(UF_ID));
        same('usb files new stick: without the note (older data) the engine\'s later word counts - a copy made there: nothing to say; «another server\'s»: said (without his look: no name)',
            [null, ['Tower', ''], ''], [$a, $b, $c]);
        $result('other_server', 'skipped', -3600);                          // the engine's word stays, older than every look from here on
        $try(fn () => rsfLook(UF_ID));
        $w['log']();
        same('usb files new stick: never connected beside itself, never «beside» it, never without the tick - nothing written',
            ['restore_files_taken', 'restore_files_own_beside', 'restore_target_adopt_confirm', [], $before],
            [$try(fn () => rsfConnect(['disk' => UF_UUID])), $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'beside'])),
             $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => false, 'how' => 'replace'])), rsfConnections(),
             [(string) file_get_contents($mark), (string) file_get_contents("$tmp/targets.ini"), $w['tree']("$tmp/disk")]]);
        $fotos = $w['tree']("$tmp/disk/Tower");
        // review F5/W5: the look after the take-over fails (a read-only mount refused here) - both desks know it is this server's all the same
        $mountSh = (string) file_get_contents("$tmp/sbin/mount");
        file_put_contents("$tmp/sbin/mount", str_replace("[[ -f '$tmp/mount-fails' ]] && exit 32", "[[ -f '$tmp/mount-fails' ]] && exit 32\n[[ -f '$tmp/ro-fails' && \",\$4,\" == *,ro,* ]] && exit 32", $mountSh));
        touch("$tmp/ro-fails");
        $r = $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'replace']));
        $after = [rsfOther(rsfCtx(UF_ID)), $bk(), ufField(rsfRows(), 'key', 'other'), is_array(rsfListRead(rsfCtx(UF_ID), rsfListFile(UF_ID)))];
        unlink("$tmp/ro-fails");
        file_put_contents("$tmp/sbin/mount", $mountSh);
        same('usb files new stick: taken over, the look after it failed - neither desk says «another server» any more, also before a run', [null, null, null, true], $after);
        $w['log']();
        $m = (array) json_decode((string) file_get_contents($mark), true);
        same('usb files new stick: taken over as the replacement - the marker names this server, the old one as heir_of, the folder and the disk\'s id go on; targets.ini as it was; let go',
            [true, UF_ID, $me, [$old], 'Tower', str_repeat('a1', 8), $before[1], null, [], $fotos],
            [$r['ok'] ?? $r, $m['id'] ?? null, $m['server_id'] ?? null, $m['heir_of'] ?? null, $m['folder'] ?? null, $m['disk_id'] ?? null, (string) file_get_contents("$tmp/targets.ini"),
             $w['mounted'](), rsfConnections(), $w['tree']("$tmp/disk/Tower")], json_encode([$r, $m]));
        $list = rsfLook(UF_ID);
        rsfReleaseAll();
        same('usb files new stick: this server\'s own again - nothing said, the old states its own; a second take-over: it is this server\'s',
            [null, ['Shares/Fotos'], [1], 'restore_target_own'],
            [rsfOther(rsfCtx(UF_ID)), array_column($list['units'], 'dir'), array_map(fn ($x) => count($x['states']), $list['units']),
             $try(fn () => rsfAdopt(['disk' => UF_UUID, 'confirm' => true, 'how' => 'replace']))]);
    } finally {
        $GLOBALS['backupFilesWriter'] = $writer;
        if ($writer === null) {
            unset($GLOBALS['backupFilesWriter']);
        }
        $w['stop']();
    }
}

/**
 * A real bad sector under a file of a state, through the whole new path (F4 point 3: «here exit 23 becomes real»): a real
 * XFS (a loop device on a device-mapper table with an error target), mounted by the office itself - read-only, nosymfollow -,
 * the whole share planned from its state and copied by the job. The copy ends with the file it could not read named, the
 * rest is there, nothing is left open, and the disk is let go.
 */
function testUsbFilesRestoreBadSector(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'xfs_bmap', 'blkid')) !== '') {
        check("usb files bad sector: not run here ($no)", true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-ufbad-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
    });
    $tmp = (string) realpath($tmp);
    $dm = 'usouf' . getmypid();
    $down = testsDmGuard($tmp, $dm);
    $sh = fn (string $c): string => (string) shell_exec("cd $tmp && { $c\n} 2>&1");
    $saved = $GLOBALS['rs'];
    $state = '2026-12-10_0300';
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        foreach (['usb/root', 'usb/uuid', 'usb/state', 'usb/data/restore', 'usb/mp'] as $d) {
            mkdir("$tmp/$d", 0700, true);
        }
        file_put_contents("$tmp/usb/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
        file_put_contents("$tmp/usb/disks.ini", '');
        file_put_contents("$tmp/usb/devs.ini", '');
        $me = (string) targetServerId(['var_ini' => "$tmp/usb/var.ini"]);
        // the disk: an image, a loop device, a device-mapper table over it (to put the bad sector in), a loop device on top to mount
        $sh("truncate -s 400M disk.img; L=\$(losetup -f --show disk.img); echo \$L >l1; echo \"0 \$(blockdev --getsz \$L) linear \$L 0\" | dmsetup create $dm; "
            . "M=\$(losetup -f --show /dev/mapper/$dm); echo \$M >l2; mkfs.xfs -q -f \$M; mount -o noatime \$M usb/mp");
        $top = "$tmp/usb/mp/Tower/Shares/zzfill/$state";
        $files = ['a/good' => random_bytes(90000), 'a/bad' => random_bytes(400000)];
        for ($i = 1; $i <= 100; $i++) {
            $files["f$i"] = "$i\n";
        }
        ufState("$tmp/usb/mp/Tower", 'Shares/zzfill', $state, 5, $me, $files, ['files' => 102, 'bytes' => 490300]);
        chmod("$tmp/usb/mp/Tower/Shares/zzfill/$state", 0777);       // the share's own top folder as here
        file_put_contents("$tmp/usb/mp/" . TARGET_MARKER, (string) json_encode(['v' => 1, 'id' => UF_ID, 'mode' => 'files', 'server_id' => $me, 'server_name' => 'Tower', 'created' => '2026-11-30T10:00',
            'folder' => 'Tower', 'disk_id' => str_repeat('a1', 8)]));
        $sh('sync -f usb/mp');
        $l1 = trim((string) file_get_contents("$tmp/l1"));
        $end = (int) trim($sh("blockdev --getsz $l1"));
        $cut = preg_match('/^\s*0: \[[^\]]*\]: (\d+)\.\.(\d+)/m', $sh('xfs_bmap ' . escapeshellarg("$top/a/bad")), $m) ? intdiv((int) $m[1] + intdiv((int) $m[2] - (int) $m[1], 2), 8) * 8 : 0;
        file_put_contents("$tmp/table", "0 $cut linear $l1 0\n$cut 8 error\n" . ($cut + 8) . ' ' . ($end - $cut - 8) . " linear $l1 " . ($cut + 8) . "\n");
        // the table with the bad sector, and a fresh loop device on top: nothing of the file in any cache
        $o = $sh("umount usb/mp; losetup -d \$(cat l2); dmsetup suspend $dm; dmsetup load $dm table; dmsetup resume $dm; M=\$(losetup -f --show /dev/mapper/$dm); echo \$M >l2; blkid -s UUID -o value \$M >uuid");
        $l2 = trim((string) file_get_contents("$tmp/l2"));
        $uuid = trim((string) file_get_contents("$tmp/uuid"));
        check('usb files bad sector: the test\'s own disk with its bad sector is there', $cut > 0 && preg_match('/^[0-9a-f-]{36}$/', $uuid) === 1, $o . " cut=$cut uuid=$uuid");
        symlink($l2, "$tmp/usb/uuid/$uuid");
        file_put_contents("$tmp/usb/targets.ini", "[target \"" . UF_ID . "\"]\nkind = usb\nmode = files\nname = USB Wohnzimmer\nfs_uuid = $uuid\nfolder = Tower\n");
        $lsblk = (string) json_encode(['blockdevices' => [['name' => basename($l2), 'path' => $l2, 'type' => 'loop', 'size' => 400 << 20, 'fstype' => 'xfs', 'uuid' => $uuid, 'mountpoint' => null]]]);
        // no stand-in for mount, umount or the mounts file: the office's own mount of a real XFS
        $ctx = ['root' => "$tmp/usb/root", 'uuid_dir' => "$tmp/usb/uuid", 'var_ini' => "$tmp/usb/var.ini", 'state' => "$tmp/usb/state", 'lsblk' => $lsblk,
                'disks_ini' => "$tmp/usb/disks.ini", 'devs_ini' => "$tmp/usb/devs.ini"];
        $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['data' => "$tmp/usb/data/restore", 'job_file' => "$tmp/usb/data/restore-job.json", 'targets_file' => "$tmp/usb/targets.ini", 'target_ctx' => $ctx]);
        unset($GLOBALS['rs']['target_open'], $GLOBALS['rs']['target_keep'], $GLOBALS['rs']['files_held'], $GLOBALS['rs']['files_seen'], $GLOBALS['rs']['files_req']);
        $mp = "$tmp/usb/root/" . UF_ID;
        $opts = fn (): ?string => preg_match('#^\S+ ' . preg_quote($mp, '#') . ' xfs (\S+) #m', (string) file_get_contents('/proc/mounts'), $m) ? $m[1] : null;
        [$mount] = rsfHold(UF_ID);
        $o = (string) $opts();
        same('usb files bad sector: the office\'s own mount of the real disk - read-only, no device files, no set-uid, no programs, no link followed',
            [$mp, [], true], [$mount, array_values(array_diff(['ro', 'noatime', 'nodev', 'nosuid', 'noexec', 'nosymfollow'], explode(',', $o))), targetMountSafe($mp, true, $ctx)], $o);
        rsfReleaseAll();
        same('usb files bad sector: let go - unmounted for real', null, $opts());
        rsfLook(UF_ID);
        rsfReleaseAll();
        $c = $w['ctx'];
        $plan = rsPlanSeal(rsfPlanWrap(rsPlanFilesFor('/mnt/user/zzfill', 'usb:' . UF_ID . ":s:$state", 'swap', false, $w['owner'], '20261214-190000', $c)), '20261214-190000');
        rsfReleaseAll();
        same('usb files bad sector: the plan of the whole share from the state', [[], ['files_open', 'copy', 'files_close']], [$plan['blockers'], array_column($plan['steps'], 'do')], json_encode($plan));
        $j = ufRun($plan, '20261214-190000-f431');
        $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
        $s = $j['steps'][1];
        $live = $w['live'];
        same('usb files bad sector: rsync\'s exit 23 from the disk - the copy ended, the file it could not read is named', ['ok', 'warning', 'copy_missed', ['a/bad'], 'ok'],
            [$j['steps'][0]['state'], $s['state'], $s['note'] ?? null, $s['missed'] ?? null, $j['steps'][2]['state']], $log . json_encode($s));
        same('usb files bad sector: the rest is there, no half file of the bad one, nothing left «not complete»', [true, "100\n", false, [], null],
            [md5((string) @file_get_contents("$live/a/good")) === md5($files['a/good']), @file_get_contents("$live/f100"), file_exists("$live/a/bad"), glob("$live/a/.bad*") ?: [], rsJournalRow($j)['fill']], $log);
        same('usb files bad sector: the disk is let go after the job - unmounted, its lock free', [null, true], [$opts(), is_resource($h = targetBusyTake(UF_ID, $ctx)) && (targetBusyFree($h) ?? true)]);
    } finally {
        rsfReleaseAll();
        $GLOBALS['rs'] = $saved;
        $left = $down();
        check('usb files bad sector: the test\'s own disk is let go - no mount, no loop device, no device-mapper table', $left === '', $left);
        $w['stop']();
    }
}

/**
 * USB piece F5: «Start here…» of an app, a stack and a VM from a disk of plain files (kind target_start). The disk is written by
 * the engine itself (UsbWrite: real nights on an XFS in a loop file), then copied onto a disk of the office's (ufDisk) and read
 * from there. Its package first onto the server, each folder into its place where nothing is, a VM's disks by the map made in
 * the plan (two vdisk1.img in two shares: two disks), templates and compose files fitted to this server; nothing started.
 */
function testUsbFilesStart(): void
{
    if (($no = usbWriteNeeds('dmsetup')) !== '') {
        check("usb files start: not run here ($no)", true);
        return;
    }
    $uuid = '0f5a0f5a-1234-4321-abcd-0123456789ab';
    $xml = "<domain type='kvm'><name>win</name><uuid>$uuid</uuid><memory unit='KiB'>262144</memory><vcpu placement='static'>1</vcpu>"
        . "<os><type arch='x86_64' machine='pc-q35-7.2'>hvm</type><loader readonly='yes' type='pflash'>/usr/share/qemu/ovmf-x64/OVMF_CODE-pure-efi.fd</loader>"
        . "<nvram>/etc/libvirt/qemu/nvram/{$uuid}_VARS-pure-efi.fd</nvram></os><devices><emulator>/usr/local/sbin/qemu</emulator>"
        . "<disk type='file' device='disk'><driver name='qemu' type='raw'/><source file='/mnt/user/domains/win/vdisk1.img'/><target dev='hdc' bus='virtio'/></disk>"
        . "<disk type='file' device='disk'><driver name='qemu' type='raw'/><source file='/mnt/cache/vmdata/win/vdisk1.img'/><target dev='hdd' bus='virtio'/></disk>"
        . "<disk type='file' device='cdrom'><driver name='qemu' type='raw'/><source file='/mnt/user/isos/virtio-uso-f5.iso'/><target dev='hda' bus='sata'/><readonly/></disk>"
        . '</devices></domain>';
    $odd = str_replace(['<name>win</name>', $uuid, '/mnt/user/domains/win/vdisk1.img', '/mnt/cache/vmdata/win/vdisk1.img'],
        ['<name>odd</name>', '0f5a0f5a-1234-4321-abcd-0123456789ac', '/mnt/user/domains/odd/vdisk1.img', '/mnt/user/elsewhere/data.img'], $xml);
    $set = "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\nfolder = vmdata/win\n[vm \"odd\"]\nkopia = yes\nfolder = domains/odd\n"
        . "[app \"web\"]\nkopia = yes\nfolder = appdata/web\n[app \"stk\"]\nkopia = yes\nfolder = appdata/stk\n";
    $w = new UsbWrite('f5start', 300, [], $set);
    $src = "{$w->t}/src/maple";
    $put = function (string $rel, string $text) use ($src): void {
        @mkdir(dirname("$src/$rel"), 0755, true);
        file_put_contents("$src/$rel", $text);
    };
    $pkg = 'UnraidSecretaryOffice/backup';
    $put('domains/win/vdisk1.img', $diskA = random_bytes(65536));
    $put('vmdata/win/vdisk1.img', $diskB = random_bytes(65536));
    $put('domains/odd/vdisk1.img', random_bytes(4096));
    $put("$pkg/vms/win/manifest.json", (string) json_encode(['interface' => 1, 'engine' => '2.98', 'kind' => 'vm', 'name' => 'win', 'folder' => 'win', 'xml' => 'win.xml', 'uuid' => $uuid,
        'disks' => [['target' => 'hdc', 'source' => '/mnt/user/domains/win/vdisk1.img'], ['target' => 'hdd', 'source' => '/mnt/cache/vmdata/win/vdisk1.img']],
        'files' => [['path' => 'win.xml', 'what' => 'xml'], ['path' => "nvram/{$uuid}_VARS-pure-efi.fd", 'what' => 'nvram']]]));
    $put("$pkg/vms/win/win.xml", $xml);
    $put("$pkg/vms/win/nvram/{$uuid}_VARS-pure-efi.fd", 'vars');
    $put("$pkg/vms/odd/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'vm', 'name' => 'odd', 'xml' => 'odd.xml', 'files' => [['path' => 'odd.xml', 'what' => 'xml']]]));
    $put("$pkg/vms/odd/odd.xml", $odd);
    $put('appdata/web/config.txt', 'web config');
    $put('appdata/web/pg/PG_VERSION', '16');
    $tpl = '<?xml version="1.0"?><Container version="2"><Name>web</Name><Repository>x/web</Repository>'
        . '<Config Name="data" Target="/data" Default="" Mode="rw" Type="Path" Display="always">/mnt/fastpool/appdata/web</Config>'
        . '<Config Name="media" Target="/media" Default="" Mode="rw" Type="Path" Display="always">/mnt/user/media-uso-f5</Config></Container>';
    $put("$pkg/apps/web/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'app', 'name' => 'web', 'type' => 'template',
        'containers' => [['name' => 'web-db', 'image' => 'postgres:16', 'inspect' => ['Mounts' => [['Type' => 'bind', 'Source' => '/mnt/fastpool/appdata/web/pg', 'Destination' => '/var/lib/postgresql/data', 'RW' => true]]]]],
        'dumps' => [['container' => 'web-db', 'type' => 'postgres']], 'files' => [['path' => 'db/postgres_web.sql.gz', 'what' => 'dump', 'container' => 'web-db', 'bytes' => 4]]]));
    $put("$pkg/apps/web/my-web.xml", $tpl);
    $put("$pkg/apps/web/db/postgres_web.sql.gz", 'dump');
    $put('appdata/stk/data.txt', 'stack data');
    $yaml = "services:\n  stk:\n    image: x/stk\n    volumes:\n      - /mnt/fastpool/appdata/stk:/data\n";
    $put("$pkg/apps/stk/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'app', 'name' => 'stk', 'type' => 'compose', 'compose' => ['project' => 'stk', 'manager_dir' => 'stk']]));
    $put("$pkg/apps/stk/compose/compose.yaml", $yaml);
    $put("$pkg/apps/stk/compose/name", "stk\n");
    $all = 'UnraidSecretaryOffice|maple|single domains|maple|single vmdata|maple|single appdata|maple|single';
    $n1 = $w->night('', [], $all);
    // a second backup: domains without snapshots and the VMs running - their states say they were copied in use
    $n2 = $w->night('timeout() { if [[ "$*" == *" virsh domstate "* ]]; then echo running; else command timeout "$@"; fi; };', [], str_replace('domains|maple|single', 'domains|maple|live', $all));
    $units = array_column($w->json('states.json')['units'] ?? [], 'parts', 'dir');
    same('usb files start: the engine wrote the VM, the app and the stack as units of their own, each with its folders and its package',
        ['ok', 'ok', ['domains/win', 'vmdata/win', 'UnraidSecretaryOffice/backup/vms/win'], ['appdata/stk', 'UnraidSecretaryOffice/backup/apps/stk'], ['domains/win'], []],
        [$n1['result'], $n2['result'], $units['VMs/win'] ?? null, $units['Apps/stk'] ?? null, $w->record('VMs/win', $n2['state'])['live'] ?? null, $w->record('VMs/win', $n1['state'])['live'] ?? null], $w->log);
    [$s1, $s2] = [$n1['state'], $n2['state']];
    $d = ufDisk('ufstart', function (string $folder) use ($w): void {
        $w->disk('cp -a Test/. ' . escapeshellarg($folder) . '/; cp -a Test/Apps/web ' . escapeshellarg("$folder/Apps/web-a1b2c3"));       // its folder called otherwise than its package
    });
    $w->close('usb files start: the engine\'s disk');
    $tmp = $d['tmp'];
    $user = $d['w']['ctx']['user'];
    $lv = "$tmp/libvirt";
    $tpls = "$tmp/templates";
    $old = getenv('OFFICE_PARTNER_BIN');
    try {
        foreach (["$lv/qemu/nvram", "$lv/qemu/swtpm/tpm-states", $tpls, "$tmp/pbin", "$tmp/projects"] as $x) {
            @mkdir($x, 0755, true);
        }
        file_put_contents("$tmp/pbin/virsh", "#!/bin/bash\nprintf '%s\\n' \"\$*\" >>'$tmp/virsh.log'\n[[ \"\$1\" == define ]] && cp \"\$2\" '$tmp/defined.xml'\nexit 0\n");
        chmod("$tmp/pbin/virsh", 0755);
        putenv("OFFICE_PARTNER_BIN=$tmp/pbin");
        $shares = ['domains', 'vmdata', 'appdata', BACKUP_OFFICE_SHARE, 'zzfill'];
        foreach (['domains', 'vmdata', 'appdata'] as $sh) {
            mkdir("$tmp/mnt/hazel/$sh", 0777);
            symlink("$tmp/mnt/hazel/$sh", "$user/$sh");
            $GLOBALS['rs']['ctx']['cfg'][$sh] = ['shareUseCache' => 'only', 'shareCachePool' => 'hazel'];
            $GLOBALS['rs']['ctx']['shares_ini'][$sh] = ['exclusive' => 'yes'];
        }
        $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['shares_ini' => array_fill_keys($shares, []), 'libvirt' => $lv, 'templates' => $tpls, 'vm_states' => ['Other' => 'shut off'],
            'compose_here' => false, 'compose_cli' => false, 'compose_root' => "$tmp/projects", 'pool_here' => fn (string $p): bool => in_array($p, ['hazel', 'cache'], true),
            'host' => ['cpus' => 4, 'mem_kib' => 8 << 20, 'bridges' => ['br0'], 'networks' => [], 'host' => 'tower']]);
        $base = $GLOBALS['rs'];
        $plan = fn (string $unit, string $state, string $stamp): array => $d['plan'](fn (string $s): array => rsfPlanStart(['usb' => $d['key'], 'unit' => $unit, 'state' => $state], $s), $stamp);
        $keys = fn (array $l): array => array_column($l, 'key');
        // the step that sets it up, and where the copies go (the disk's own two steps around them, files_close at the end)
        $start = fn (array $p): array => array_values(array_filter($p['steps'], fn ($x) => $x['do'] === 'files_start'))[0] ?? [];
        $tos = fn (array $p): array => array_column(array_filter($p['steps'], fn ($x) => $x['do'] === 'copy'), 'to');
        $restore = "$user/" . BACKUP_OFFICE_SHARE . '/restore/' . UF_ID;

        // ---- the VM: two disks named vdisk1.img in two shares
        $p = $plan('VMs/win', $s1, '20261215-100000');
        $map = ['/mnt/user/domains/win/vdisk1.img' => "$user/domains/win/vdisk1.img", '/mnt/cache/vmdata/win/vdisk1.img' => "$user/vmdata/win/vdisk1.img"];
        $folder = "$restore-start-20261215-100000/win";
        same('usb files start: a VM - the package into the restore folder first, each folder into its share, then defined by the map made here; nothing blocks',
            [[], ['files_open', 'copy', 'copy', 'copy', 'files_start', 'files_close'], ["$folder/.uso-backup", "$user/domains/win", "$user/vmdata/win"], $map, true, ['comes', 'comes', 'iso_missing']],
            [$p['blockers'], array_column($p['steps'], 'do'), $tos($p), $start($p)['map'] ?? null, $start($p)['define'] ?? null,
             array_column($p['options']['disks'] ?? [], 'here')], json_encode($p));
        same('usb files start: … what it says: from the disk, its package and folders, the map, the ISO that isn\'t here, a copy\'s word; nothing in use',
            ['note.usb_from', 'note.usb_plain', 'note.usb_start_iso', 'note.usb_start_map', 'note.usb_start', 'note.usb_start_foreign'], $keys($p['notes']));
        $j = ufRun($p, '20261215-100000-f501');
        $defined = (string) @file_get_contents("$tmp/defined.xml");
        same('usb files start: the job - each disk in its own share with its own content, the package on the server, defined with both new paths, its UEFI variables put; nothing started',
            [['ok', 'ok', 'ok', 'ok', 'ok', 'ok'], true, true, true, true, true, 'vars', 0],
            [array_column($j['steps'], 'state'), @file_get_contents("$user/domains/win/vdisk1.img") === $diskA, @file_get_contents("$user/vmdata/win/vdisk1.img") === $diskB,
             is_file("$folder/.uso-backup/manifest.json"), str_contains($defined, "$user/domains/win/vdisk1.img"), str_contains($defined, "$user/vmdata/win/vdisk1.img"),
             @file_get_contents("$lv/qemu/nvram/{$uuid}_VARS-pure-efi.fd"), preg_match('/^(start|autostart)/m', (string) @file_get_contents("$tmp/virsh.log"))],
            (string) @file_get_contents(rsDir($j['id']) . '/log.txt') . json_encode($j['steps']) . $defined);
        // by the file's name alone (the partner's way, rspRewriteXml: a disk that is there by name) both would be one file
        [$byName] = rspRewriteXml($xml, "$user/domains/win");
        same('usb files start: … by the file\'s name alone both disks would point at the same file (why the map is made by folder)', 2,
            substr_count($byName, "$user/domains/win/vdisk1.img"));
        same('usb files start: … the journal names it as started from the USB disk, the disk let go', ['target_start', 'vm', 'win', false],
            [$j['kind'], $j['target']['one']['kind'] ?? null, $j['target']['one']['name'] ?? null, str_contains((string) file_get_contents('/proc/mounts'), $d['mp'])]);
        // every conflict named before anything runs: the folders hold data now, the VM is defined, a share isn't here
        $GLOBALS['rs']['vm_states'] = ['win' => 'shut off'];
        $GLOBALS['rs']['ctx']['now'] = [];
        unset($GLOBALS['rs']['ctx']['shares_ini']['vmdata']);
        $p = $plan('VMs/win', $s1, '20261215-101000');
        same('usb files start: again - the folders that hold data now, the VM defined here, the share that isn\'t here: all named in the plan, nothing run',
            ['restore_partner_one_vm_defined', 'restore_partner_share_needed', 'restore_partner_start_exists'], (function (array $b): array {
                $b = array_values(array_unique($b));
                sort($b);
                return $b;
            })($keys($p['blockers'])), json_encode($p['blockers']));
        $GLOBALS['rs'] = $base;
        $GLOBALS['rs']['ctx']['now'] = [];
        same('usb files start: … and never over the restore folder of a start that is there', ['restore_exists'],
            array_values(array_intersect($keys($plan('VMs/win', $s1, '20261215-100000')['blockers']), ['restore_exists'])));
        // the state copied while the VM ran: said before anything is copied
        exec('rm -rf ' . escapeshellarg("$user/domains/win") . ' ' . escapeshellarg("$user/vmdata/win"));
        $GLOBALS['rs']['vm_states'] = ['Other' => 'shut off'];
        $p = $plan('VMs/win', $s2, '20261215-102000');
        same('usb files start: a state copied while the VM ran - said before anything else, and no blocker', [[], 1, 'note.usb_live_vm'],
            [$p['blockers'], count(array_filter($p['notes'], fn ($n) => $n['key'] === 'note.usb_live_vm')), $keys($p['notes'])[1] ?? null], json_encode($p['notes']));
        // a disk the state doesn't hold: the VM is not defined, said, the rest comes
        $p = $plan('VMs/odd', $s1, '20261215-103000');
        same('usb files start: a VM whose disk lies outside its folders - not defined (said, and how to go on), its folder still comes',
            [[], false, 'start_vm_disk_outside', '/mnt/user/elsewhere/data.img', ['comes', 'not', 'iso_missing'], true, 'after.usb_start_vm_by_hand'],
            [$p['blockers'], $start($p)['define'] ?? null, $start($p)['define_why'] ?? null, $start($p)['define_disk'] ?? null, array_column($p['options']['disks'] ?? [], 'here'),
             in_array('note.usb_start_vm_disk', $keys($p['notes']), true), $p['after'][0]['key'] ?? null], json_encode($p));

        // ---- the unit's folder on the disk and its package's folder are not called the same (two names that come out the same)
        $p = $plan('Apps/web-a1b2c3', $s1, '20261215-103500');
        same('usb files start: a unit whose folder has the suffix and its package hasn\'t: its package is found, nothing blocks', [[], 'web'], [$p['blockers'], $p['target']['name'] ?? null], json_encode($p));

        // ---- an app's template with a pool that isn't here and a share that isn't either
        $p = $plan('Apps/web', $s1, '20261215-104000');
        $folder = "$restore-start-20261215-104000/web";
        same('usb files start: a template - the pool that isn\'t here fitted to the share, the share that isn\'t here named, its dump named as the spare (the database\'s folder comes), then only ⟦Add Container⟧; nothing blocks',
            [[], ['files_open', 'copy', 'copy', 'files_start', 'files_close'], [['/mnt/fastpool/appdata', '/mnt/user/appdata']], ['/mnt/user/media-uso-f5'], ['after.usb_start_dumps_spare', 'after.usb_start_app']],
            [$p['blockers'], array_column($p['steps'], 'do'), $p['options']['templates'][0]['mapped'] ?? null, $p['options']['templates'][0]['missing'] ?? null,
             array_slice($keys($p['after']), 0, 2)], json_encode($p));
        $j = ufRun($p, '20261215-104000-f502');
        $t = (string) @file_get_contents("$tpls/my-web.xml");
        same('usb files start: … the job - its folder in place, the fitted template in Unraid\'s templates, the original beside it in the package; a warning for the share that is missing',
            ['warnings', 'web config', true, false, $tpl], [$j['result'], @file_get_contents("$user/appdata/web/config.txt"), str_contains($t, '>/mnt/user/appdata/web<'), str_contains($t, 'fastpool'),
             @file_get_contents("$folder/.uso-backup/my-web.xml.original")], json_encode($j['steps']));
        $p = $plan('Apps/web', $s1, '20261215-105000');
        same('usb files start: … a second time: its folder holds data and its template is here - named before anything runs',
            [['restore_partner_start_exists'], true], [$keys($p['blockers']), in_array('note.usb_start_template_there', $keys($p['notes']), true)]);

        // ---- a stack without the Compose Manager; made days later from the package on the server, the USB disk gone by then
        $p = $plan('Apps/stk', $s1, '20261215-106000');
        $folder = "$restore-start-20261215-106000/stk";
        same('usb files start: a stack, no Compose Manager here - said in the plan, nothing blocks', [[], true], [$p['blockers'], in_array('note.usb_start_no_manager', $keys($p['notes']), true)]);
        $j = ufRun($p, '20261215-106000-f503');
        $k = $j['steps'][3]['params']['stacks'][0] ?? [];
        same('usb files start: … the job - its data in place, the stack waits in the package (fitted there, the original beside), nothing in the Compose Manager\'s projects',
            ['stack data', 'no_manager', "$folder/.uso-backup/compose", true, $yaml, []],
            [@file_get_contents("$user/appdata/stk/data.txt"), $k['state'] ?? null, $k['path'] ?? null, str_contains((string) @file_get_contents("$folder/.uso-backup/compose/compose.yaml"), '/mnt/user/appdata/stk:/data'),
             @file_get_contents("$folder/.uso-backup/compose/compose.yaml.original"), glob("$tmp/projects/*") ?: []], json_encode($j['steps']));
        $d['die']();
        $GLOBALS['rs']['compose_here'] = true;
        $r = rspStackLater($j['id'], 'stk')['stack'] ?? [];
        same('usb files start: … later, the USB disk dead: «Create the stack now» makes it from the package on the server, fitted, not started',
            ['created', true, 'created'], [$r['state'] ?? null, str_contains((string) @file_get_contents("$tmp/projects/stk/compose.yaml"), '/mnt/user/appdata/stk:/data'),
             rsJournal($j['id'])['steps'][3]['params']['stacks'][0]['state'] ?? null]);
        $d['live_again']();
    } finally {
        $old === false ? putenv('OFFICE_PARTNER_BIN') : putenv("OFFICE_PARTNER_BIN=$old");
        $d['stop']();
    }
}

/**
 * Review F5b: «Start here…» guards, on a disk the real engine wrote. (1) a vdisk that did not arrive whole - the copy can only warn - is never
 * defined into a VM: every new path of the map must be a plain file of its size on the USB disk; (2/3) a link anywhere in a package (compose/,
 * tpm/<uuid>) blocks the plan, and the places that write refuse one too; (4) a template path on a pool that is here, whose share does not lie on
 * it here, is fitted like a missing pool; (5) two disks that would become one file block the plan
 */
function testUsbFilesStartGuards(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'xfs_bmap')) !== '') {
        check("usb files start guards: not run here ($no)", true);
        return;
    }
    $vm = fn (string $name, string $uu, array $paths): string => "<domain type='kvm'><name>$name</name><uuid>$uu</uuid><memory unit='KiB'>262144</memory><vcpu placement='static'>1</vcpu>"
        . "<os><type arch='x86_64' machine='pc-q35-7.2'>hvm</type></os><devices><emulator>/usr/local/sbin/qemu</emulator>"
        . implode('', array_map(fn ($p, $k) => "<disk type='file' device='disk'><driver name='qemu' type='raw'/><source file='$p'/><target dev='vd" . chr(97 + $k) . "' bus='virtio'/></disk>", $paths, array_keys($paths)))
        . '</devices></domain>';
    $uWin = '0f5a0f5a-1234-4321-abcd-0123456789b1';
    $uTpm = '0f5a0f5a-1234-4321-abcd-0123456789b2';
    $set = "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n[vm \"tpm\"]\nkopia = yes\nfolder = domains/tpm\n[vm \"dup\"]\nkopia = yes\nfolder = domains/dup\n"
        . "[app \"web\"]\nkopia = yes\nfolder = appdata/web\n[app \"stk\"]\nkopia = yes\nfolder = appdata/stk\n";
    $w = new UsbWrite('f5guard', 300, [], $set);
    $src = "{$w->t}/src/maple";
    $put = function (string $rel, string $text) use ($src): void {
        @mkdir(dirname("$src/$rel"), 0755, true);
        file_put_contents("$src/$rel", $text);
    };
    $pkg = 'UnraidSecretaryOffice/backup';
    $vmPkg = function (string $name, string $uu, array $paths) use ($put, $pkg, $vm): void {
        $put("$pkg/vms/$name/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'vm', 'name' => $name, 'xml' => "$name.xml", 'uuid' => $uu, 'host' => 'tower',
            'files' => [['path' => "$name.xml", 'what' => 'xml']]]));
        $put("$pkg/vms/$name/$name.xml", $vm($name, $uu, $paths));
    };
    // win: its manifest says this host («tower»: a new server named like the old one) - nothing but the map stands between a lost disk and libvirt
    $put('domains/win/vdisk1.img', random_bytes(262144));
    $vmPkg('win', $uWin, ['/mnt/user/domains/win/vdisk1.img']);
    $put('domains/tpm/vdisk1.img', random_bytes(4096));
    $vmPkg('tpm', $uTpm, ['/mnt/user/domains/tpm/vdisk1.img']);
    $put('domains/dup/vdisk1.img', random_bytes(4096));
    $vmPkg('dup', '0f5a0f5a-1234-4321-abcd-0123456789b3', ['/mnt/user/domains/dup/vdisk1.img', '/mnt/disk1/domains/dup/vdisk1.img']);
    $put('appdata/web/config.txt', 'web config');
    $put("$pkg/apps/web/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'app', 'name' => 'web', 'type' => 'template', 'containers' => [], 'files' => []]));
    $put("$pkg/apps/web/my-web.xml", '<?xml version="1.0"?><Container version="2"><Name>web</Name><Repository>x/web</Repository>'
        . '<Config Name="data" Target="/data" Default="" Mode="rw" Type="Path" Display="always">/mnt/cache/appdata/web</Config>'
        . '<Config Name="conf" Target="/conf" Default="" Mode="rw" Type="Path" Display="always">/mnt/hazel/appdata/web/conf</Config>'
        . '<Config Name="media" Target="/media" Default="" Mode="rw" Type="Path" Display="always">/mnt/cache/media-uso-f5b/web</Config></Container>');
    $put('appdata/stk/data.txt', 'stack data');
    $put("$pkg/apps/stk/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'app', 'name' => 'stk', 'type' => 'compose', 'compose' => ['project' => 'stk', 'manager_dir' => 'stk']]));
    $put("$pkg/apps/stk/compose/compose.yaml", "services:\n  stk:\n    image: x/stk\n");
    $n1 = $w->night('', [], 'UnraidSecretaryOffice|maple|single domains|maple|single appdata|maple|single');
    $s1 = $n1['state'];
    same('usb files start guards: the engine wrote the units', 'ok', $n1['result'], $w->log);
    $bad = ['cut' => 0, 'bmap' => ''];
    $d = ufDisk('ufguard', function (string $folder) use ($w, $s1, &$bad): void {
        $w->disk('cp -a Test/. ' . escapeshellarg($folder) . '/');
        $out = dirname($folder, 3);
        @mkdir("$out/victim", 0755, true);
        @mkdir("$out/victim2", 0755, true);
        file_put_contents("$out/victim/compose.yaml", "services:\n  other:\n    volumes:\n      - /mnt/fastpool/appdata/other:/data\n");
        // stk's package: compose/ a link to a folder of this server; tpm's package: tpm/<uuid> a link
        foreach (glob("$folder/Apps/stk/*/UnraidSecretaryOffice/backup/apps/stk/compose") ?: [] as $c) {
            exec('rm -rf ' . escapeshellarg($c));
            symlink("$out/victim", $c);
        }
        foreach (glob("$folder/VMs/tpm/*/UnraidSecretaryOffice/backup/vms/tpm") ?: [] as $c) {
            @mkdir("$c/tpm", 0755);
            symlink("$out/victim2", "$c/tpm/0f5a0f5a-1234-4321-abcd-0123456789b2");
        }
        // where win's vdisk1.img lies on the device: 8 sectors in its middle become unreadable later
        $f = "$folder/VMs/win/$s1/domains/win/vdisk1.img";
        exec('sync -f ' . escapeshellarg($folder) . ' && xfs_bmap ' . escapeshellarg($f), $o);
        if (preg_match('/^\s*0: \[[^\]]*\]: (\d+)\.\.(\d+)/m', implode("\n", $o), $m)) {
            $bad['cut'] = intdiv((int) $m[1] + intdiv((int) $m[2] - (int) $m[1], 2), 8) * 8;
        }
        $bad['bmap'] = implode(' | ', $o);
        // review M2: two more states of web whose records name a folder of the office's own as well - its share; its engine's data folder
        // (review F1: and one naming the backup place in another share, settings.ini's dumps_share)
        foreach (['2001-01-01_0101' => BACKUP_OFFICE_SHARE . '/planted', '2001-01-01_0102' => 'appdata/usoengine', '2001-01-01_0103' => 'domains/unraid-backup/vms/planted'] as $st => $part) {
            $u = "$folder/Apps/web";
            exec('cp -a ' . escapeshellarg("$u/$s1") . ' ' . escapeshellarg("$u/$st"));
            @mkdir("$u/$st/$part", 0755, true);
            file_put_contents("$u/$st/$part/planted.txt", 'planted');
            $rec = (array) json_decode((string) file_get_contents("$u/.uso/$s1.json"), true);
            $rec['parts'][] = $part;
            file_put_contents("$u/.uso/$st.json", json_encode(['state' => $st, 'seq' => $rec['seq'] + 50] + $rec) . "\n");
        }
    });
    $w->close('usb files start guards: the engine\'s disk');
    $tmp = $d['tmp'];
    $user = $d['w']['ctx']['user'];
    $lv = "$tmp/libvirt";
    $tpls = "$tmp/templates";
    $old = getenv('OFFICE_PARTNER_BIN');
    try {
        foreach (["$lv/qemu/nvram", "$lv/qemu/swtpm/tpm-states", $tpls, "$tmp/pbin", "$tmp/projects"] as $x) {
            @mkdir($x, 0755, true);
        }
        file_put_contents("$tmp/pbin/virsh", "#!/bin/bash\nprintf '%s\\n' \"\$*\" >>'$tmp/virsh.log'\n[[ \"\$1\" == define ]] && cp \"\$2\" '$tmp/defined.xml'\nexit 0\n");
        chmod("$tmp/pbin/virsh", 0755);
        putenv("OFFICE_PARTNER_BIN=$tmp/pbin");
        $shares = ['domains', 'appdata', BACKUP_OFFICE_SHARE, 'zzfill'];
        foreach (['domains', 'appdata'] as $sh) {
            mkdir("$tmp/mnt/hazel/$sh", 0777);
            symlink("$tmp/mnt/hazel/$sh", "$user/$sh");
            $GLOBALS['rs']['ctx']['cfg'][$sh] = ['shareUseCache' => 'only', 'shareCachePool' => 'hazel'];
            $GLOBALS['rs']['ctx']['shares_ini'][$sh] = ['exclusive' => 'yes'];
        }
        // pools here: hazel (where domains and appdata lie) and cache (nothing of appdata on it); this host is «tower», as the old one
        $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['shares_ini' => array_fill_keys($shares, []), 'libvirt' => $lv, 'templates' => $tpls, 'vm_states' => ['Other' => 'shut off'],
            'compose_here' => false, 'compose_cli' => false, 'compose_root' => "$tmp/projects", 'pool_here' => fn (string $p): bool => in_array($p, ['hazel', 'cache'], true),
            'host' => ['cpus' => 4, 'mem_kib' => 8 << 20, 'bridges' => ['br0'], 'networks' => [], 'host' => 'tower']]);
        @mkdir("$tmp/mnt/cache", 0755);
        $plan = fn (string $unit, string $stamp): array => $d['plan'](fn (string $s): array => rsfPlanStart(['usb' => $d['key'], 'unit' => $unit, 'state' => $s1], $s), $stamp);
        $start = fn (array $p): array => array_values(array_filter($p['steps'], fn ($x) => $x['do'] === 'files_start'))[0] ?? [];
        $keys = fn (array $l): array => array_column($l, 'key');
        $restore = "$user/" . BACKUP_OFFICE_SHARE . '/restore/' . UF_ID;

        // ---- (0) review M2: a record naming a folder of the office's own - its share (the backup place, the restore folder), its engine's data
        // folder (rsGuardPaths(), as every planner of his): never planned there, said which
        $ub = $GLOBALS['rs']['ub_data'] ?? null;
        $GLOBALS['rs']['ub_data'] = "$user/appdata/usoengine";
        $settings = $GLOBALS['rs']['settings'] ?? null;
        $m2 = [];
        try {
            foreach (['2001-01-01_0101', '2001-01-01_0102', '2001-01-01_0103'] as $st) {
                // review F1: the backup place wherever settings.ini puts it - here in the share domains (<share>/unraid-backup, an older setup)
                $GLOBALS['rs']['settings'] = $st === '2001-01-01_0103' ? ['general' => ['dumps_share' => ['domains']]] : $settings;
                try {
                    $p = rsfPlanStart(['usb' => $d['key'], 'unit' => 'Apps/web', 'state' => $st], '20261215-140000');
                } finally {
                    rsfReleaseAll();
                }
                $m2[] = [$keys($p['blockers']), array_map(fn ($b) => [$b['params']['path'], $b['params']['office']], array_values(array_filter($p['blockers'], fn ($b) => $b['key'] === 'restore_files_start_office'))),
                         array_column(array_filter($p['options']['parts'], fn ($x) => $x['here'] === 'taken'), 'part')];
            }
        } finally {
            $GLOBALS['rs']['ub_data'] = $ub;
            if ($ub === null) {
                unset($GLOBALS['rs']['ub_data']);
            }
            $GLOBALS['rs']['settings'] = $settings;
            if ($settings === null) {
                unset($GLOBALS['rs']['settings']);
            }
        }
        same('usb files start guards: review M2 - a record naming the office\'s share or its engine\'s data folder: never planned there, said which',
            [[['restore_files_start_office'], [['/mnt/user/' . BACKUP_OFFICE_SHARE . '/planted', '/mnt/user/' . BACKUP_OFFICE_SHARE]], [BACKUP_OFFICE_SHARE . '/planted']],
             [['restore_files_start_office'], [['/mnt/user/appdata/usoengine', "$user/appdata/usoengine"]], ['appdata/usoengine']],
             [['restore_files_start_office'], [['/mnt/user/domains/unraid-backup/vms/planted', '/mnt/user/domains/unraid-backup']], ['domains/unraid-backup/vms/planted']]], $m2, json_encode($m2));
        same('usb files start guards: review M2 - nothing written there', [false, false, false],
            [file_exists("$user/" . BACKUP_OFFICE_SHARE . '/planted'), file_exists("$user/appdata/usoengine"), file_exists("$user/domains/unraid-backup")]);

        // ---- (1) win: a vdisk that is not whole on the server when it is to be defined - none, cut short, a link: never defined, the disk named
        $p = $plan('VMs/win', '20261215-150000');
        same('usb files start guards: win plans clean, defined by the map', [[], true], [$p['blockers'], $start($p)['define'] ?? null], json_encode($p));
        $cut = function (array $s) use ($user): void {
            if ($s['do'] === 'files_start') {
                $f = "$user/domains/win/vdisk1.img";
                $h = fopen($f, 'r+');
                ftruncate($h, 4096);
                fclose($h);
            }
        };
        $j = ufRun($p, '20261215-150000-b501', $cut);
        same('usb files start guards: … its vdisk cut short on the server before it is defined: not defined, a warning naming the disk',
            [['ok', 'ok', 'ok', 'warning', 'ok'], 'usb_start_vm_gone', "$user/domains/win/vdisk1.img", false],
            [array_column($j['steps'], 'state'), $j['steps'][3]['note'] ?? null, $j['steps'][3]['params']['disk'] ?? null, is_file("$tmp/defined.xml")], json_encode($j['steps']));
        exec('rm -rf ' . escapeshellarg("$user/domains/win") . ' ' . escapeshellarg("$restore-start-20261215-150000"));
        $p = $plan('VMs/win', '20261215-151000');
        $j = ufRun($p, '20261215-151000-b502', function (array $s) use ($user, $tmp): void {
            if ($s['do'] === 'files_start') {
                rename("$user/domains/win/vdisk1.img", "$tmp/vd-aside");
                symlink("$tmp/vd-aside", "$user/domains/win/vdisk1.img");
            }
        });
        same('usb files start guards: … a link where its vdisk should be: not defined', [['ok', 'ok', 'ok', 'warning', 'ok'], 'usb_start_vm_gone', false],
            [array_column($j['steps'], 'state'), $j['steps'][3]['note'] ?? null, is_file("$tmp/defined.xml")], json_encode($j['steps']));
        exec('rm -rf ' . escapeshellarg("$user/domains/win") . ' ' . escapeshellarg("$restore-start-20261215-151000") . ' ' . escapeshellarg("$tmp/vd-aside"));
        // the real thing: 8 sectors of it unreadable on the USB disk, the disk answers otherwise - the copy warns, rsync leaves no file
        $p = $plan('VMs/win', '20261215-152000');
        $dm = 'usoufguard' . getmypid();
        $l1 = trim((string) file_get_contents("$tmp/l1"));
        $end = (int) trim((string) shell_exec('blockdev --getsz ' . escapeshellarg($l1)));
        $c = $bad['cut'];
        file_put_contents("$tmp/badtable", "0 $c linear $l1 0\n$c 8 error\n" . ($c + 8) . ' ' . ($end - $c - 8) . " linear $l1 " . ($c + 8) . "\n");
        check('usb files start guards: … the bad sector lies inside the disk', $c > 0 && $c + 8 < $end, $bad['bmap']);
        shell_exec("cd $tmp && dmsetup suspend --noflush --nolockfs $dm && dmsetup load $dm badtable && dmsetup resume $dm 2>&1");
        $j = ufRun($p, '20261215-152000-b503');
        shell_exec("cd $tmp && dmsetup suspend --noflush --nolockfs $dm && dmsetup load $dm table && dmsetup resume $dm 2>&1");
        same('usb files start guards: … a sector of it unreadable on the USB disk: the copy warns, the VM is not defined, the disk named, no virsh define',
            [['ok', 'ok', 'warning', 'warning', 'ok'], 'usb_start_vm_gone', "$user/domains/win/vdisk1.img", false, false],
            [array_column($j['steps'], 'state'), $j['steps'][3]['note'] ?? null, $j['steps'][3]['params']['disk'] ?? null, is_file("$tmp/defined.xml"),
             str_contains((string) @file_get_contents("$tmp/virsh.log"), 'define')], json_encode($j['steps']));
        exec('rm -rf ' . escapeshellarg("$user/domains/win"));

        // ---- (2) stk: its package's compose/ a link to a folder of this server
        $victim = "$tmp/victim/compose.yaml";
        $before = (string) file_get_contents($victim);
        $p = $plan('Apps/stk', '20261215-153000');
        same('usb files start guards: a link in the package (compose/) blocks the plan, named', [['restore_files_start_link'], 'UnraidSecretaryOffice/backup/apps/stk/compose'],
            [$keys($p['blockers']), $p['blockers'][0]['params']['path'] ?? null], json_encode($p['blockers']));
        // and the place that writes refuses it as well (the partner path's too): a package on the server whose compose/ is a link
        $pk = "$tmp/pk-stk/.uso-backup";
        mkdir($pk, 0755, true);
        symlink("$tmp/victim", "$pk/compose");
        $undo = [];
        $r = rspStartStack(['kind' => 'app', 'name' => 'stk', 'type' => 'compose', 'compose' => ['project' => 'stk']], $pk, $undo);
        same('usb files start guards: … rspStartStack refuses a compose/ that is a link - nothing fitted through it', ['failed', 'package_link', $before, false],
            [$r['state'] ?? null, $r['note'] ?? null, (string) file_get_contents($victim), file_exists("$victim.original")]);
        unlink("$pk/compose");
        mkdir("$pk/compose");
        symlink($victim, "$pk/compose/compose.yaml.original");
        file_put_contents("$pk/compose/compose.yaml", "services:\n  s:\n    volumes:\n      - /mnt/fastpool/appdata/s:/d\n");
        $r = rspStartStack(['kind' => 'app', 'name' => 'stk', 'type' => 'compose', 'compose' => ['project' => 'stk']], $pk, $undo);
        same('usb files start guards: … and a link inside it', ['failed', 'package_link', $before], [$r['state'] ?? null, $r['note'] ?? null, (string) file_get_contents($victim)]);

        // ---- (3) tpm: the package's tpm/<uuid> a link
        $p = $plan('VMs/tpm', '20261215-154000');
        same('usb files start guards: a link in the package (tpm/<uuid>) blocks the plan', ['restore_files_start_link'], $keys($p['blockers']), json_encode($p['blockers']));
        $pv = "$tmp/pk-tpm";
        mkdir("$pv/.uso-backup/tpm", 0755, true);
        file_put_contents("$pv/.uso-backup/tpm.xml", $vm('tpm', $uTpm, ['/mnt/user/domains/tpm/vdisk1.img']));
        symlink("$tmp/victim2", "$pv/.uso-backup/tpm/$uTpm");
        mkdir("$user/domains/tpm", 0755, true);
        file_put_contents("$user/domains/tpm/vdisk1.img", 'x');
        $jj = ['id' => '20261215-154000-b504', 'steps' => []];
        $undo = [];
        $r = rspStartVm($jj, 0, ['kind' => 'vm', 'name' => 'tpm', 'xml' => 'tpm.xml', 'uuid' => $uTpm, 'host' => 'tower'], $pv, $lv, ['Other' => 'shut off'], $undo,
            ['/mnt/user/domains/tpm/vdisk1.img' => "$user/domains/tpm/vdisk1.img"]);
        same('usb files start guards: … rspStartVm refuses a TPM state that is a link - none put, nothing defined', ['failed', 'package_link', false, false],
            [$r['state'] ?? null, $r['note'] ?? null, file_exists("$lv/qemu/swtpm/tpm-states/$uTpm") || is_link("$lv/qemu/swtpm/tpm-states/$uTpm"), is_file("$tmp/defined.xml")]);
        exec('rm -rf ' . escapeshellarg("$user/domains/tpm"));

        // ---- (4) web: /mnt/cache/appdata/web - cache is here, appdata does not lie on it; /mnt/hazel/appdata/web/conf - it does; /mnt/cache/media-uso-f5b - no such share
        $p = $plan('Apps/web', '20261215-155000');
        $t = $p['options']['templates'][0] ?? [];
        same('usb files start guards: a template path on a pool that is here, its share not on it: fitted like a missing pool; one on the share\'s pool stays; a share not here named',
            [[], [['/mnt/cache/appdata', '/mnt/user/appdata']], ['/mnt/cache/media-uso-f5b'], true, true],
            [$p['blockers'], $t['mapped'] ?? null, $t['missing'] ?? null, in_array('note.usb_start_mapped', $keys($p['notes']), true), in_array('note.usb_start_missing', $keys($p['notes']), true)], json_encode($p));
        $j = ufRun($p, '20261215-155000-b505');
        $x = (string) @file_get_contents("$tpls/my-web.xml");
        same('usb files start guards: … the template put binds where the data went', ['warning', true, true, true],
            [$j['steps'][3]['state'] ?? null, str_contains($x, '>/mnt/user/appdata/web<'), str_contains($x, '>/mnt/hazel/appdata/web/conf<'), str_contains($x, '>/mnt/cache/media-uso-f5b/web<')], json_encode($j['steps']) . $x);

        // ---- (5) dup: /mnt/user/domains/dup/vdisk1.img and /mnt/disk1/domains/dup/vdisk1.img would be one file here
        $p = $plan('VMs/dup', '20261215-156000');
        same('usb files start guards: two disks that would become one file block the plan', ['restore_files_start_disk_twice'], $keys($p['blockers']), json_encode($p['blockers']));
    } finally {
        $old === false ? putenv('OFFICE_PARTNER_BIN') : putenv("OFFICE_PARTNER_BIN=$old");
        $d['stop']();
    }
}

/** A hold for targetMountForRead(): the shared one taken back after the turn - or not ($share false: someone took the disk between the two steps) */
final class UfHold
{
    public static bool $share = true;
    /** @var list<int> */
    public static array $ops = [];
    public mixed $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_lock(int $op): bool
    {
        self::$ops[] = $op;
        return ($op & ~LOCK_NB) !== LOCK_SH || self::$share;
    }

    public function stream_close(): void
    {
    }
}

/**
 * Review K6: a read/write mount nobody holds is put up read-only for a reader, its hold turned to the only one for the moment and back.
 * When the shared hold can't be taken back (the engine took the disk between the two steps of flock(2)), the reader holds nothing: not read.
 */
function testUsbFilesReadHoldBack(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufhold-' . getmypid();
    $had = in_array('ufhold', stream_get_wrappers(), true);
    $had || stream_wrapper_register('ufhold', UfHold::class);
    $out = [];
    foreach ([true, false] as $share) {
        exec('rm -rf ' . escapeshellarg($tmp));
        $w = ufWorld($tmp);
        try {
            targetMount(UF_ID, UF_UUID, false, $w['ctx']);               // a killed engine step's mount
            $was = $w['mounted']();
            UfHold::$share = $share;
            UfHold::$ops = [];
            $h = fopen('ufhold://busy', 'r');
            $got = targetMountForRead(UF_ID, UF_UUID, $h, $w['ctx']);
            fclose($h);
            $out[] = [$was, $got === null ? null : basename($got), $w['mounted'](), UfHold::$ops];
            targetUnmount(UF_ID, $w['ctx']);
        } finally {
            $w['stop']();
        }
    }
    $had || stream_wrapper_unregister('ufhold');
    $ro = TARGET_MOUNT_OPTS . ',ro';
    same('usb files read hold back: a read/write mount nobody holds - put up read-only; read only with the shared hold taken back, else nothing (review K6)',
        [['rw,' . TARGET_MOUNT_OPTS, UF_ID, $ro, [LOCK_EX | LOCK_NB, LOCK_SH | LOCK_NB]], ['rw,' . TARGET_MOUNT_OPTS, null, $ro, [LOCK_EX | LOCK_NB, LOCK_SH | LOCK_NB]]], $out, json_encode($out));
}

/** Review K1: the ISO another server's XML names is looked at only as a clean path below /mnt/<disk, pool or share>/ here, awake - never a URL, never elsewhere */
final class UfProbe
{
    /** @var list<string> */
    public static array $seen = [];
    public mixed $context;

    public function url_stat(string $path, int $flags): array|false
    {
        self::$seen[] = $path;
        return false;
    }
}

function testUsbFilesStartIso(): void
{
    $had = in_array('ufprobe', stream_get_wrappers(), true);
    $had || stream_wrapper_register('ufprobe', UfProbe::class);
    UfProbe::$seen = [];
    $saved = $GLOBALS['rs'];
    $GLOBALS['rs']['shares_ini'] = ['isos' => [], 'nowhere' => []];          // Unraid's list of the shares here
    $xml = fn (string $iso): string => "<domain type='kvm'><name>iso</name><uuid>0f5a0f5a-1234-4321-abcd-0123456789c1</uuid><devices>"
        . "<disk type='file' device='cdrom'><driver name='qemu' type='raw'/><source file='$iso'/><target dev='hda' bus='sata'/><readonly/></disk></devices></domain>";
    $ctx = ['asleep' => ['disk3' => true, 'hazel' => true], 'fs' => ['disk3' => 'xfs', 'hazel' => 'zfs', 'cache' => 'btrfs'], 'settings' => [],
            'cfg' => ['isos' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel'], 'nowhere' => ['shareUseCache' => 'only', 'shareCachePool' => 'gone']]];
    $out = [];
    foreach (['ufprobe://example.invalid/a.iso', '/etc/passwd', '/mnt/disk3/isos/a.iso', '/mnt/user/isos/a.iso', '/mnt/user/nowhere/a.iso', '/mnt/uso-k1-none/isos/a.iso', '/mnt/user/gone/a.iso'] as $iso) {
        $plan = ['notes' => [], 'blockers' => [], 'options' => []];
        $start = ['name' => 'iso', 'to' => '/nonexistent/iso', 'libvirt' => '/nonexistent'];
        $read = ['package' => ['xml' => $xml($iso), 'manifest' => ['interface' => 1, 'kind' => 'vm', 'name' => 'iso', 'uuid' => '0f5a0f5a-1234-4321-abcd-0123456789c1']], 'files' => [], 'sizes' => []];
        rsfStartVmPlan($plan, $start, $read, ['missed' => []], [], '/mnt/user', [], $ctx);
        $out[] = [$plan['options']['disks'][0]['here'] ?? null, array_values(array_intersect(array_column($plan['notes'], 'key'), ['note.usb_start_iso', 'note.usb_start_iso_unchecked']))];
    }
    $had || stream_wrapper_unregister('ufprobe');
    $GLOBALS['rs'] = $saved;
    $un = ['iso_unchecked', ['note.usb_start_iso_unchecked']];
    $gone = ['iso_missing', ['note.usb_start_iso']];
    same('usb files start iso: a URL, a path outside /mnt, a sleeping disk, a share on a sleeping pool, a share whose parts aren\'t known - not looked at, said «not checked»; '
        . 'a clean path on nothing asleep - looked at; a share this server doesn\'t have - missing; the URL never reached', [[$un, $un, $un, $un, $un, $gone, $gone], []], [$out, UfProbe::$seen], json_encode($out));
}

/**
 * 2026-12-21 (an app set up from a USB disk on another server: its template with <Network>br0</Network> and <MyIP>, put in place
 * unchanged, not a word): a fixed address in what is put in place - a template's MyIP on a network of its own, a compose file's
 * ipv4_address/ipv6_address - is said in the plan as a warning (the old server named when known), the file never changed.
 * None for a template without one, on bridge, one that stays (a template or project of that name here), or this server's own
 * package in «Restore…»; another server's package there (a new server) says it too.
 */
function testUsbFilesStartFixedIp(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-uffixip-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $saved = $GLOBALS['rs'];
    try {
        @mkdir("$tmp/templates", 0755, true);
        @mkdir("$tmp/projects/here-stack", 0755, true);
        $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['pool_here' => fn (string $p): bool => false, 'shares_ini' => ['appdata' => []], 'templates' => "$tmp/templates",
            'compose_here' => true, 'compose_cli' => false, 'compose_root' => "$tmp/projects", 'docker_nets' => ['proxynet' => 'bridge', 'lan-mv' => 'macvlan', 'br0' => 'ipvlan']]);
        $tpl = fn (string $net, string $ip): string => '<?xml version="1.0"?><Container version="2"><Name>Web-Shop</Name><Repository>x/web</Repository>'
            . "<Network>$net</Network><MyIP>$ip</MyIP><Shell>sh</Shell>"
            . '<Config Name="data" Target="/data" Default="" Mode="rw" Type="Path" Display="always">/mnt/user/appdata/shop</Config></Container>';
        $fixed = fn (array $p): array => array_values(array_filter($p['notes'], fn ($n) => str_starts_with($n['key'], 'note.start_fixed_ip')));
        $app = function (array $templates, array $compose = [], string $server = '', string $type = 'template', string $project = 'web') use ($tmp): array {
            $plan = ['notes' => [], 'blockers' => [], 'after' => [], 'options' => ['templates' => []], 'target' => ['name' => 'web']];
            $start = ['do' => 'files_start', 'kind' => 'app', 'name' => 'web', 'to' => "$tmp/restore/web", 'templates' => "$tmp/templates"];
            $read = ['package' => ['manifest' => ['interface' => 1, 'kind' => 'app', 'name' => 'web', 'type' => $type, 'compose' => ['project' => $project, 'manager_dir' => $project]],
                'templates' => $templates, 'compose' => $compose, 'dumps' => [], 'spare' => false]];
            rsfStartAppPlan($plan, $start, $read, [], [], $server);
            return $plan;
        };

        // a template from the old server: br0 and its address - said, the server named when known; its file as it came
        $p = $app(['my-Web-Shop.xml' => $tpl('br0', '192.168.50.63')], [], 'Tower-alt');
        same('usb files start fixed ip: a template with br0 and MyIP - one warning in the plan, with its name, address, network and the old server; nothing blocks',
            [[['key' => 'note.start_fixed_ip', 'params' => ['name' => 'Web-Shop', 'ip' => '192.168.50.63', 'net' => 'br0', 'server' => 'Tower-alt'], 'warn' => true]], []],
            [$fixed($p), $p['blockers']], json_encode($p['notes']));
        $p = $app(['my-Web-Shop.xml' => $tpl('br0.7', '192.168.50.63')]);
        same('usb files start fixed ip: … the old server not known (this server\'s own disk), a VLAN network: the same warning without a name', [['note.start_fixed_ip_unnamed', 'br0.7', false]],
            array_map(fn ($n) => [$n['key'], $n['params']['net'], isset($n['params']['server'])], $fixed($p)));
        // its words are true for this server's own disk too: they say «another server», never «the old server» (there may be none)
        $own = $fixed($p)[0] ?? ['key' => '?', 'params' => []];
        $words = array_combine($ls = ['de', 'en', 'es', 'fr', 'it'], array_map(fn ($l) => officeNotifyText('restore', $own['key'], $own['params'], $l), $ls));
        same('usb files start fixed ip: … its words, de', 'Web-Shop behält die feste Adresse 192.168.50.63 im Netzwerk br0.7. Läuft die App noch auf einem anderen Server, ändere die Adresse vor dem Start — sonst ist sie zweimal im Netz.', $words['de']);
        same('usb files start fixed ip: … its words speak of another server, never of an old one, in all five languages', array_fill_keys($ls, [true, false]),
            array_map(fn ($t) => [(bool) preg_match('/anderen Server|another server|otro servidor|autre serveur|altro server/', $t), (bool) preg_match('/\b(alte|old|antiguo|ancien|vecchio)\b/u', $t)], $words));
        $p = $app(['my-Web-Shop.xml' => $tpl('bond0', '192.168.50.63')], [], hostname());
        same('usb files start fixed ip: … a server called as this one is not told apart by its name: unnamed', ['note.start_fixed_ip_unnamed'], array_column($fixed($p), 'key'));
        [$fit] = rsfFitText($tpl('br0', '192.168.50.63'), fn (string $x): bool => false, fn (string $x): bool => true);
        check('usb files start fixed ip: … the template as the job fits it keeps its network and address (never changed)',
            str_contains($fit, '<Network>br0</Network>') && str_contains($fit, '<MyIP>192.168.50.63</MyIP>'), $fit);

        // no warning: no address, bridge, host, an empty MyIP, a template of that name here (it stays)
        $none = [];
        foreach ([['br0', ''], ['bridge', '172.17.0.9'], ['host', '192.168.50.63'], ['container:db', '192.168.50.63']] as [$net, $ip]) {
            $none[] = $fixed($app(['my-web.xml' => $tpl($net, $ip)]));
        }
        $none[] = $fixed($app(['my-plain.xml' => '<?xml version="1.0"?><Container version="2"><Name>plain</Name><Repository>x/plain</Repository><Network>bridge</Network></Container>']));
        file_put_contents("$tmp/templates/my-there.xml", 'kept');
        $p = $app(['my-there.xml' => $tpl('br0', '192.168.50.63')]);
        $none[] = $fixed($p);
        same('usb files start fixed ip: no warning - no address on br0, bridge, host, another container\'s network, a template without one, one that stays here (that one said)',
            [[], [], [], [], [], [], true], [...$none, in_array('note.usb_start_template_there', array_column($p['notes'], 'key'), true)]);

        // a compose stack: ipv4_address/ipv6_address under a network - per service; none in a .env, none without; a project here stays
        $yaml = "services:\n  web:\n    image: x/web\n    networks:\n      br0:\n        ipv4_address: \"192.168.50.64\"   # the old one\n        ipv6_address: fd00::64\n"
            . "  db:\n    image: x/db\n    networks:\n      - default\nnetworks:\n  br0:\n    external: true\n    ipam:\n      config:\n        - subnet: 192.168.50.0/24\n";
        $p = $app([], ['compose.yaml' => $yaml, '.env' => "ipv4_address: 10.0.0.1\n"], 'Tower-alt', 'compose', 'shop');
        same('usb files start fixed ip: a stack - each fixed address of a service with its network, the old server named; a .env and a subnet are none',
            [['web', '192.168.50.64', 'br0', 'Tower-alt'], ['web', 'fd00::64', 'br0', 'Tower-alt']],
            array_map(fn ($n) => [$n['params']['name'], $n['params']['ip'], $n['params']['net'], $n['params']['server']], $fixed($p)), json_encode($p['notes']));
        same('usb files start fixed ip: … a stack without a fixed address - none; a project of that name here (it stays) - none',
            [[], []], [$fixed($app([], ['compose.yaml' => "services:\n  web:\n    image: x/web\n    ports:\n      - 8080:80\n"], '', 'compose', 'shop')),
                        $fixed($app([], ['compose.yaml' => $yaml], '', 'compose', 'here-stack'))]);
        same('usb files start fixed ip: rsFixedIps - a list item\'s network, quotes, a template\'s escaped name',
            [[['name' => 'app', 'ip' => '10.1.2.3', 'net' => 'lan']], [['name' => 'A&B', 'ip' => '192.168.1.5', 'net' => 'eth0']]],
            [rsFixedIps("services:\n  app:\n    networks:\n      lan:\n        - ipv4_address: '10.1.2.3'\nnetworks:\n  lan:\n    external: true\n    name: lan-mv\n", 'compose', 'x'),
             rsFixedIps('<Container><Name>A&amp;B</Name><Network>eth0</Network><MyIP> 192.168.1.5 </MyIP></Container>', 'template', 'x')]);

        // review: only a network on the LAN - never one of Docker's own (pihole/unbound's dns_net, a proxy bridge), never a ${VAR}
        $svcNet = fn (string $net, string $ip, string $decl): string => "services:\n  pihole:\n    image: x/pihole\n    networks:\n      $net:\n        ipv4_address: $ip\n"
            . "  unbound:\n    image: x/unbound\n    networks:\n      $net:\n        ipv4_address: 172.30.0.3\nnetworks:\n  $net:\n$decl";
        $tplNet = fn (string $net, string $ip): string => "<Container version=\"2\"><Name>px</Name><Network>$net</Network><MyIP>$ip</MyIP></Container>";
        same('usb files start fixed ip: none on a network of Docker\'s own - a stack\'s own bridge (driver bridge, none, external bridge, not declared), a template on a bridge network here, '
            . 'one Docker here doesn\'t know, Docker off; none for a ${VAR} or a word as address',
            [[], [], [], [], [], [], [], [], []],
            [rsFixedIps($svcNet('dns_net', '172.30.0.2', "    driver: bridge\n    ipam:\n      config:\n        - subnet: 172.30.0.0/24\n"), 'compose', 'x'),
             rsFixedIps($svcNet('dns_net', '172.30.0.2', "    ipam:\n      config:\n        - subnet: 172.30.0.0/24\n"), 'compose', 'x'),
             rsFixedIps($svcNet('proxynet', '172.18.0.5', "    external: true\n"), 'compose', 'x'),
             rsFixedIps("services:\n  web:\n    networks:\n      br0:\n        ipv4_address: 192.168.50.9\n", 'compose', 'x'),
             rsFixedIps($tplNet('proxynet', '172.18.0.5'), 'template', 'x'),
             rsFixedIps($tplNet('oldlan', '192.168.50.5'), 'template', 'x'),
             (function () use ($tplNet): array {
                 $GLOBALS['rs']['docker_nets'] = null;          // Docker off: nothing known of its networks
                 $r = rsFixedIps($tplNet('lan-mv', '192.168.50.5'), 'template', 'x');
                 $GLOBALS['rs']['docker_nets'] = ['proxynet' => 'bridge', 'lan-mv' => 'macvlan', 'br0' => 'ipvlan'];
                 return $r;
             })(),
             rsFixedIps($svcNet('br0', '${WEB_IP}', "    external: true\n"), 'compose', 'x') === [['name' => 'unbound', 'ip' => '172.30.0.3', 'net' => 'br0']] ? [] : ['${VAR} taken'],
             rsFixedIps($tplNet('br0', 'auto'), 'template', 'x')]);
        same('usb files start fixed ip: … said on the LAN - a stack\'s macvlan or ipvlan network, an external br0 (each service), one-line flow style; a template on br0 or on a macvlan network here',
            [['pihole', 'unbound'], ['pihole', 'unbound'], ['pihole', 'unbound'], [['name' => 'web', 'ip' => '192.168.1.5', 'net' => 'br0']], ['192.168.50.5'], ['192.168.50.5, fd00::5']],
            [array_column(rsFixedIps($svcNet('lan', '192.168.50.2', "    driver: macvlan\n    driver_opts:\n      parent: br0\n"), 'compose', 'x'), 'name'),
             array_column(rsFixedIps($svcNet('lan', '192.168.50.2', "    driver: ipvlan\n"), 'compose', 'x'), 'name'),
             array_column(rsFixedIps($svcNet('br0', '192.168.50.2', "    external: true\n"), 'compose', 'x'), 'name'),
             rsFixedIps("services:\n  web:\n    networks:\n      br0: { ipv4_address: 192.168.1.5 }\nnetworks:\n  br0:\n    external: true\n", 'compose', 'x'),
             array_column(rsFixedIps($tplNet('lan-mv', '192.168.50.5'), 'template', 'x'), 'ip'),
             array_column(rsFixedIps($tplNet('br0', '192.168.50.5 fd00::5'), 'template', 'x'), 'ip')]);

        // «Restore…» of a package's template: another server's (a new server) - said; this server's own - not; the same file here - not
        @mkdir("$tmp/place/apps/web", 0700, true);
        file_put_contents("$tmp/place/apps/web/my-Web-Shop.xml", $tpl('br0', '192.168.50.63'));
        $pkg = ['path' => "$tmp/place/apps/web", 'compose' => null, 'containers' => [['name' => 'Web-Shop', 'template' => 'my-Web-Shop.xml']]];
        $items = [['from' => "$tmp/place/apps/web/my-Web-Shop.xml", 'to' => "$tmp/templates/my-Web-Shop.xml", 'what' => 'template', 'now' => 'missing']];
        $cfg = fn (?string $other, array $items): array => $fixed(rsPlanConfigFor(['id' => 'web', 'name' => 'web'], $pkg, null, $items, '20261221-120000', "$tmp/flash", other: $other));
        same('usb files start fixed ip: «Restore…» of another server\'s package - the warning, named or not; this server\'s own - none; nothing to put (the same) - none',
            [['note.start_fixed_ip'], ['note.start_fixed_ip_unnamed'], [], []],
            [array_column($cfg('Tower-alt', $items), 'key'), array_column($cfg('', $items), 'key'), $cfg(null, $items), $cfg('Tower-alt', [['now' => 'same'] + $items[0]])]);
        same('usb files start fixed ip: the words in all five languages, with name, address, network (and the server)', [true, true],
            array_map(fn ($k) => !array_filter(['de', 'en', 'es', 'fr', 'it'], fn ($l) => !str_contains((string) (json_decode((string) file_get_contents(OFFICE_WEB . "/desks/restore/lang/$l.json"), true)[$k] ?? ''), '{ip}')),
                ['note.start_fixed_ip', 'note.start_fixed_ip_unnamed']));
    } finally {
        $GLOBALS['rs'] = $saved;
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/**
 * Review W1: this server's own USB target in Kopia mode whose marker names another server (a new USB stick here) - «Take over as this
 * server's»: only with the tick, only its marker written anew (this server's id, its repository id and its date kept), nothing else on
 * the disk, targets.ini as it was; both desks know it at once. Refused for a disk whose marker is this server's, for an unknown target.
 */
function testUsbKopiaAdoptOwn(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufkadopt-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp);
    try {
        $old = $w['server'];
        $try = $w['try'];
        $repo = 'abcdef0123456789abcdef01';
        file_put_contents("$tmp/targets.ini", "[target \"" . UF_ID . "\"]\nkind = usb\nmode = kopia\nname = USB Kopia\nfs_uuid = " . UF_UUID . "\nconfig = /app/config/uso-" . UF_ID . ".config\nrepo = $repo\n");
        $mark = "$tmp/disk/" . TARGET_MARKER;
        file_put_contents($mark, (string) json_encode(['v' => 1, 'id' => UF_ID, 'mode' => 'kopia', 'server_id' => $old, 'server_name' => 'Tower', 'created' => '2026-11-30T10:00', 'repo' => $repo]));
        @mkdir("$tmp/disk/" . TARGET_REPO_DIR, 0700, true);
        file_put_contents("$tmp/disk/" . TARGET_REPO_DIR . '/kopia.repository.f', 'the repository');
        same('usb kopia adopt own: a disk whose marker is this server\'s - nothing to take over', 'restore_target_own', $try(fn () => rstAdoptOwn(['target' => UF_ID, 'confirm' => true])));
        file_put_contents("$tmp/var.ini", "regGUID=\"9999-8888-abcd-0123456789AB\"\n");             // the new stick
        $me = (string) targetServerId($w['ctx']);
        targetMarkerWordWrite(UF_ID, 'other_server', 'Tower', $w['ctx']);                       // as the engine's next night read it (testUsbWriteMarkerWord)
        $bk = fn () => ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini"] + $w['ctx']), 'id', 'other');
        $seen = [targetOtherMark(UF_ID, $w['ctx']), $bk()];
        $before = [(string) file_get_contents("$tmp/targets.ini"), $w['tree']("$tmp/disk/" . TARGET_REPO_DIR), (string) file_get_contents($mark)];
        $w['log']();
        same('usb kopia adopt own: said on both desks; without the tick, for a target not known - nothing written, nothing mounted',
            [['Tower', 'Tower'], 'restore_target_adopt_confirm', 'target_unknown', $before, []],
            [$seen, $try(fn () => rstAdoptOwn(['target' => UF_ID, 'confirm' => false])), $try(fn () => rstAdoptOwn(['target' => 'ffffffff', 'confirm' => true])),
             [(string) file_get_contents("$tmp/targets.ini"), $w['tree']("$tmp/disk/" . TARGET_REPO_DIR), (string) file_get_contents($mark)], $w['log']()]);
        // round 4 (review Z3): a marker that names another repository than targets.ini's - never taken over
        $good = (string) file_get_contents($mark);
        file_put_contents($mark, (string) json_encode(['repo' => str_repeat('9', 24)] + (array) json_decode($good, true)));
        $wrong = [$try(fn () => rstAdoptOwn(['target' => UF_ID, 'confirm' => true])), $w['log']()];
        file_put_contents($mark, $good);
        same('usb kopia adopt own (round 4, review Z3; round 5, K4): another repository in the marker than recorded - refused with its own words, nothing mounted', ['restore_target_adopt_repo', []], $wrong);
        $r = $try(fn () => rstAdoptOwn(['target' => UF_ID, 'confirm' => true]));
        $m = (array) json_decode((string) file_get_contents($mark), true);
        same('usb kopia adopt own: taken over - the marker names this server, its repository id and date kept; the repository and targets.ini as they were; let go; neither desk says «another server»',
            [true, UF_ID, 'kopia', $me, $repo, '2026-11-30T10:00', [$before[0], $before[1]], ['mount ' . TARGET_MOUNT_OPTS, 'sync', 'umount'], null, null, null],
            [$r['ok'] ?? $r, $m['id'] ?? null, $m['mode'] ?? null, $m['server_id'] ?? null, $m['repo'] ?? null, $m['created'] ?? null,
             [(string) file_get_contents("$tmp/targets.ini"), $w['tree']("$tmp/disk/" . TARGET_REPO_DIR)], $w['log'](), $w['mounted'](), targetOtherMark(UF_ID, $w['ctx']), $bk()], json_encode([$r, $m]));
        same('usb kopia adopt own: a second time - it is this server\'s', 'restore_target_own', $try(fn () => rstAdoptOwn(['target' => UF_ID, 'confirm' => true])));
    } finally {
        $w['stop']();
    }
}

/**
 * Review K3/F2: a template, or any file of compose/ its project gets (not only the YAML: a seed.sql, a Dockerfile), bigger than a file is
 * ever read whole (RSF_RECORD_MAX) is never fitted or copied in part - the plan says it before anything is copied (rsfStartLook() `big`),
 * the step refuses, says which, the package keeps it as it came
 */
function testUsbFilesStartTooBig(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufbig-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $saved = $GLOBALS['rs'];
    try {
        @mkdir("$tmp/templates", 0755, true);
        @mkdir("$tmp/projects", 0755, true);
        $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['pool_here' => fn (string $p): bool => false, 'shares_ini' => ['appdata' => []], 'templates' => "$tmp/templates",
            'compose_here' => false, 'compose_cli' => false, 'compose_root' => "$tmp/projects"]);
        $cases = [
            'template' => ['my-web.xml', '<?xml version="1.0"?><Container version="2"><Name>web</Name><Repository>x/web</Repository>'
                . '<Config Name="data" Target="/data" Default="" Mode="rw" Type="Path" Display="always">/mnt/hazel/appdata/web</Config>'
                . str_repeat('<!-- filler -->', intdiv(RSF_RECORD_MAX, 15) + 10) . '</Container>', ['type' => 'template', 'containers' => [], 'files' => []]],
            'compose' => ['compose/compose.yaml', "services:\n  web:\n    image: x/web\n    volumes:\n      - /mnt/hazel/appdata/web:/data\n" . str_repeat("# filler line\n", intdiv(RSF_RECORD_MAX, 14) + 10),
                ['type' => 'compose', 'compose' => ['project' => 'web', 'manager_dir' => 'web']]],
            'seed' => ['compose/seed.sql', str_repeat("INSERT INTO t VALUES (1);\n", intdiv(RSF_RECORD_MAX, 26) + 20000), ['type' => 'compose', 'compose' => ['project' => 'web', 'manager_dir' => 'web']]],
            'dockerfile' => ['compose/Dockerfile', "FROM x/web\n" . str_repeat("# filler line\n", intdiv(RSF_RECORD_MAX, 14) + 10), ['type' => 'compose', 'compose' => ['project' => 'web', 'manager_dir' => 'web']]],
        ];
        $looked = [];
        foreach ($cases as $what => [$rel, $text, $more]) {
            $folder = "$tmp/$what/web";
            $dir = "$folder/" . RSP_INSIDE;
            @mkdir(dirname("$dir/$rel"), 0755, true);
            file_put_contents("$dir/manifest.json", (string) json_encode(['interface' => 1, 'kind' => 'app', 'name' => 'web'] + $more));
            if (str_starts_with($rel, 'compose/') && $rel !== 'compose/compose.yaml') {
                file_put_contents("$dir/compose/compose.yaml", "services:\n  web:\n    image: x/web\n");          // the YAML itself small
            }
            file_put_contents("$dir/$rel", $text);
            $looked[$what] = rsfStartLook($folder, RSP_INSIDE, [], 'app')['big'];
            $j = ['steps' => [['do' => 'files_start', 'kind' => 'app', 'name' => 'web', 'to' => $folder, 'templates' => "$tmp/templates"]]];
            $r = rsfDoStart($j, 0);
            same("usb files start too big, $what: refused, the file named - nothing fitted, no .original, nothing put in place",
                ['failed', 'usb_start_too_big', "$dir/$rel", md5($text), false, [], []],
                [$r['state'] ?? null, $r['note'] ?? null, $r['params']['path'] ?? null, md5((string) file_get_contents("$dir/$rel")), file_exists("$dir/$rel.original"),
                 array_values(array_diff((array) scandir("$tmp/templates"), ['.', '..'])), array_values(array_diff((array) scandir("$tmp/projects"), ['.', '..']))], json_encode($r));
        }
        same('usb files start too big: the plan sees each before anything is copied (rsfStartLook big: the file in its package)',
            ['template' => 'my-web.xml', 'compose' => 'compose/compose.yaml', 'seed' => 'compose/seed.sql', 'dockerfile' => 'compose/Dockerfile'], $looked);
    } finally {
        $GLOBALS['rs'] = $saved;
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/**
 * Review M3, K2, K8, M1, K3, K5 (the restore tester's findings, round 3): a disk mounted for reading is «being read» on both desks
 * for as long as it is mounted, and only then; it is let go once nobody reads it, also after two readers each left it to the other
 * (the agent kept it for the next click while a restore job read it, the job's end found it held); his rows follow a disk plugged
 * in or out within seconds; «Look for backup disks» notes the mark of this server's own disk at once; a found disk says what its
 * server called it; «furthest back» is the oldest state on the disk.
 */
function testUsbFilesReadMount(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-ufread-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp);
    $writer = $GLOBALS['backupFilesWriter'] ?? null;
    $GLOBALS['backupFilesWriter'] = true;
    $GLOBALS['rs']['target_backup_runs'] = false;
    try {
        $try = $w['try'];
        $me = $w['server'];
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $me, ['a.jpg' => 'a']);
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-05_0300', 2, $me, ['a.jpg' => 'a']);
        ufState("$tmp/disk/Tower", 'Apps/web', '2026-12-03_0300', 1, $me, ['x' => 'x']);
        // Mr. Backupsy's look: his flock not seen at all (through /mnt/user it need not show in /proc/locks)
        $bk = fn () => ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini", 'locks' => ''] + $w['ctx']), 'id', 'reading');
        $rs = fn () => ufField(rsfRows(), 'key', 'reading');
        $both = fn () => [$rs(), $bk(), $w['mounted']() !== null];

        // the agent keeps it for the next click: mounted read-only, «being read» on both desks
        $GLOBALS['rs']['target_keep'] = 45;
        $list = rsfLook(UF_ID);
        rsfReleaseAll();
        $kept = $both();
        // K5: how far back the disk goes - its oldest state, not the unit whose newest is oldest
        $short = rsfListShort($list);
        same('usb read mount (review M3, K5): kept for the next click - mounted read-only, «being read» on both desks (Mr. Backupsy by the mount, his lock unseen); '
            . '«furthest back» the oldest state on the disk', [[true, true, true], ['unit' => 'Shares/Fotos', 'time' => (int) strtotime('2026-12-01 03:00')]], [$kept, $short['oldest'] ?? null]);

        // a restore job reads it (another process: its own hold) while the agent keeps it; the agent lets go first - the job's hold
        // stops it unmounting - and the job ends without letting go (killed): mounted, nobody reading
        $agent = $GLOBALS['rs']['target_open'];
        unset($GLOBALS['rs']['target_open']);
        $GLOBALS['rs']['target_keep'] = 0;
        rsfHold(UF_ID);
        $job = $GLOBALS['rs']['target_open'];
        unset($GLOBALS['rs']['files_held']);
        $GLOBALS['rs']['target_open'] = $agent;
        rstDrop(UF_ID);
        $left = [$both(), isset($GLOBALS['rs']['target_open'][UF_ID])];
        fclose($job[UF_ID]['lock']);
        $GLOBALS['rs']['target_open'] = [];
        $w['log']();
        $GLOBALS['rs']['sweep_next'] = 0.0;
        rstIdleTick(1000.0);
        same('usb read mount (review M3): the agent let go while a job held it, the job ended without letting go - nobody reads it: the next tick lets the disk go, '
            . 'and neither desk says «being read» any more', [[[true, true, true], false], ['umount'], [false, false, false]], [$left, $w['log'](), $both()]);
        // a disk held by a reader right now is never taken from it; a backup run going: not touched
        rsfHold(UF_ID);
        $held = $GLOBALS['rs']['target_open'];
        $GLOBALS['rs']['target_open'] = [];
        $w['log']();
        $GLOBALS['rs']['sweep_next'] = 0.0;
        rstIdleTick(1000.0);
        $a = [$w['log'](), $w['mounted']() !== null];
        $GLOBALS['rs']['target_open'] = $held;
        rsfReleaseAll();
        same('usb read mount (review M3): a disk another reader holds is never let go by the tick - the reader\'s own end does it', [[[], true], [false, false, false]], [$a, $both()]);

        // round 4 (review A1): the agent holds the lock alone for the moment it lets the disk go - a restore job asking then waits a few seconds
        // (`target_wait`, set by rsJob()); the page's own request never waits
        $alone = function (float $for) use ($tmp) {
            $p = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "x"; usleep((int) ($argv[2] * 1e6));', "$tmp/state/target-" . UF_ID . '/busy', (string) $for],
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
            fread($pipes[1], 1);                           // it holds the lock now
            return [$p, $pipes];
        };
        $a1 = [];
        foreach ([0, RST_JOB_WAIT] as $wait) {
            $GLOBALS['rs']['target_wait'] = $wait;
            [$p, $pipes] = $alone(1.0);
            $t0 = hrtime(true);
            $a1[] = [$try(fn () => rsfHold(UF_ID)[0] !== '' ? 'held' : '?'), (hrtime(true) - $t0) / 1e9 >= 0.5];
            rsfReleaseAll();
            fclose($pipes[1]);
            proc_close($p);
        }
        unset($GLOBALS['rs']['target_wait']);
        $w['log']();
        same('usb read mount (round 4, review A1): the lock held alone for a moment - the page\'s request says «busy» at once, a restore job waits and reads',
            [['restore_target_busy', false], ['held', true]], $a1);

        // round 4 (review A2): something outside the office's lock still stands on the disk (a shell in its folder, a leftover rsync) - the
        // reader's end and the sweep never detach it lazily: it stays mounted, both desks say «being read», said in the log once; let go once free
        $GLOBALS['rs']['target_keep'] = 0;
        touch("$tmp/umount-busy");
        rsfHold(UF_ID);
        $w['log']();
        rsfReleaseAll();
        $a2 = [$w['log'](), $both()];
        $GLOBALS['rs']['sweep_next'] = 0.0;
        rstIdleTick(1000.0);
        $GLOBALS['rs']['sweep_next'] = 0.0;
        rstIdleTick(1020.0);
        $a2[] = [$w['log'](), $both(), array_keys($GLOBALS['rs']['sweep_said'] ?? [])];
        unlink("$tmp/umount-busy");
        $GLOBALS['rs']['sweep_next'] = 0.0;
        rstIdleTick(1040.0);
        $a2[] = [$w['log'](), $both(), array_keys($GLOBALS['rs']['sweep_said'] ?? [])];
        same('usb read mount (round 4, review A2): busy outside the lock - never detached lazily, the disk stays mounted and «being read» on both desks, '
            . 'tried again by each sweep (said once); once free, let go',
            [['umount busy'], [true, true, true], [['umount busy', 'umount busy'], [true, true, true], [UF_ID]], [['umount'], [false, false, false], []]], $a2);

        // K2: «being read» only while really mounted - kept here, but the disk let go underneath: not said
        $GLOBALS['rs']['target_keep'] = 45;
        rsfLook(UF_ID);
        rsfReleaseAll();
        targetUnmount(UF_ID, $w['ctx']);
        $k2 = [$rs(), $bk(), isset($GLOBALS['rs']['target_open'][UF_ID])];
        rstDrop(UF_ID);
        $GLOBALS['rs']['target_keep'] = 0;
        same('usb read mount (review K2): kept here but not mounted - neither desk says «being read»', [false, false, true], $k2);

        // K8: his rows follow a disk plugged in or out, mounted or let go, within seconds (device links and mounts only)
        $GLOBALS['rs']['plug'] = null;
        $n = 0;
        $scan = function () use (&$n): array {
            $n++;
            return [];
        };
        $h = fn (float $now) => ['now' => $now, 'scan' => $scan, 'hired' => fn (): bool => true, 'state_file' => "$tmp/targets.ini"];
        $seen = [];
        rstPlugTick($h(100.0));
        $seen[] = $n;
        unlink("$tmp/uuid/" . UF_UUID);
        rstPlugTick($h(101.0));
        $seen[] = $n;
        rstPlugTick($h(104.0));
        $seen[] = $n;
        rstPlugTick($h(108.0));
        $seen[] = $n;
        symlink("$tmp/dev-sdx1", "$tmp/uuid/" . UF_UUID);
        rstPlugTick($h(112.0));
        $seen[] = $n;
        same('usb read mount (review K8): his state looked at anew when his disk is plugged out or in - the first look only notes, nothing between two looks, nothing when nothing changed',
            [0, 0, 1, 1, 2], $seen);

        // round 4 (tester N2): another server wrote a newer state since his last reading - «Look for backup disks» reads the states anew: his row's newest is the disk's
        $newest = fn () => array_values(array_filter(rsfRows(), fn ($r) => $r['key'] === UF_ID))[0]['list']['newest'] ?? null;
        $n2 = [$newest()];
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-07_0300', 3, $me, ['a.jpg' => 'a']);
        $n2[] = $newest();
        rstLook();
        $n2[] = $newest();
        same('usb read mount (round 4, tester N2): after «Look for backup disks» his row\'s newest state is the one on the disk, not that of his last reading',
            [(int) strtotime('2026-12-05 03:00'), (int) strtotime('2026-12-05 03:00'), (int) strtotime('2026-12-07 03:00')], $n2);
        // M1: «Look for backup disks» reads the mark of this server's own disk and notes it for both desks at once
        $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(['server_id' => str_repeat('e', 16), 'server_name' => 'NewBox', 'target_name' => 'Keller'] + $m));
        $before = [rsfOther(rsfCtx(UF_ID)), ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini"] + $w['ctx']), 'id', 'other')];
        rstLook();
        $after = [rsfOther(rsfCtx(UF_ID)), ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini"] + $w['ctx']), 'id', 'other')];
        same('usb read mount (review M1): «Look for backup disks» notes the mark of this server\'s own disk - another server\'s shown on both desks at once, '
            . 'never only after «States…» → «Read again»', [[null, null], ['NewBox', 'NewBox']], [$before, $after]);
        // round 4 (review Z1): the next look gets no answer from the disk (not mounted for the look, or too slow) - that says nothing of its mark
        $GLOBALS['rs']['target_ctx']['unseen'] = [UF_UUID => true];
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m));
        rstLook();
        unset($GLOBALS['rs']['target_ctx']['unseen']);
        same('usb read mount (round 4, review Z1): a look that did not see the disk - the other server\'s mark still said on both desks', ['NewBox', 'NewBox'],
            [rsfOther(rsfCtx(UF_ID)), ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini"] + $w['ctx']), 'id', 'other')]);
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m));
        rstLook();
        same('usb read mount (review M1): its own mark again - looked for, nothing said any more', [null, null],
            [rsfOther(rsfCtx(UF_ID)), ufField(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini"] + $w['ctx']), 'id', 'other')]);
    } finally {
        $GLOBALS['backupFilesWriter'] = $writer;
        $w['stop']();
    }

    // K3: a disk of another server, found: what that server called it (its marker's target_name), kept in his note
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        $m = (array) json_decode((string) file_get_contents("$tmp/disk/" . TARGET_MARKER), true);
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($m + ['target_name' => 'Testdisk 6540']));
        rstLook();
        same('usb read mount (review K3): a found disk keeps what its server called it - for the take-over dialog', ['Testdisk 6540'], array_column(rstRead()['found'], 'target_name'));
    } finally {
        $w['stop']();
    }
}

/**
 * Round 6 (review 5 F5/K1): a reader's or a take-over's unmount says what stopped it - something stands on the mount (busy), the disk
 * does not answer (a sync or umount left behind: never a second one beside it), unmounted but the filesystem not let go (held). The
 * take-over says each as it is (target_adopt_held only for busy). Stand-ins: mount table, umount, sync; a «left behind» umount is a
 * process of the test's own.
 */
function testTargetUnmountWhy(): void
{
    $tmp = hardeningTmp('unmountwhy');
    foreach (['bin', 'root', 'xfs'] as $d) {
        @mkdir("$tmp/$d", 0700, true);
    }
    $id = '5e5e00a1';
    $mp = "$tmp/root/$id";
    file_put_contents("$tmp/bin/umount", "#!/bin/bash\necho \"umount \$*\" >> '$tmp/ev'\nmp=\"\${@: -1}\"\n"
        . "[ -f '$tmp/umount-busy' ] && [ \"\$1\" != -l ] && exit 32\n[ -f '$tmp/umount-slow' ] && [ \"\$1\" != -l ] && exec sleep 30\ngrep -v \" \$mp xfs \" '$tmp/mounts' > '$tmp/mounts.new'; mv '$tmp/mounts.new' '$tmp/mounts'\n");
    file_put_contents("$tmp/bin/sync", "#!/bin/sh\necho \"sync \$*\" >> '$tmp/ev'\nexit 0\n");
    chmod("$tmp/bin/umount", 0755);
    chmod("$tmp/bin/sync", 0755);
    $ctx = ['root' => "$tmp/root", 'mounts' => "$tmp/mounts", 'bin' => "$tmp/bin", 'sys_xfs' => "$tmp/xfs", 'mount_wait' => 10];
    $put = function (bool $ro) use ($tmp, $mp): void { @mkdir($mp, 0700, true); file_put_contents("$tmp/mounts", "$tmp/sdz1 $mp xfs " . ($ro ? 'ro' : 'rw') . ",noatime 0 0\n"); };
    $ev = function () use ($tmp): array { $e = @file("$tmp/ev", FILE_IGNORE_NEW_LINES) ?: []; @unlink("$tmp/ev"); return array_map(fn ($l) => explode(' ', $l)[0], $e); };
    $mounted = fn (): bool => targetMountSource($mp, $ctx) !== null;
    $adopt = function () use ($id, $ctx): string {
        try {
            targetAdoptUnheld($id, 'USB', $ctx);
            return 'on';
        } catch (Problem $p) {
            return $p->key . ':' . ($p->params['name'] ?? '?');
        }
    };
    $was = $GLOBALS['targetLeft'] ?? null;
    $a = [];
    // something stands on it: busy, stays mounted; the take-over says so
    $put(true);
    touch("$tmp/umount-busy");
    $a[] = [targetUnmount($id, $ctx, false, $why), $why, $mounted(), $ev()];
    $a[] = [$adopt(), $mounted(), $ev()];
    unlink("$tmp/umount-busy");
    // an umount of this target left behind, still waiting: no second one, at once «does not answer»; the take-over says that, never «stands on it»
    $p = proc_open(['sleep', '30'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    $GLOBALS['targetLeft'][$id] = $p;
    $t0 = hrtime(true);
    $a[] = [targetUnmount($id, $ctx, false, $why), $why, $mounted(), $ev(), (hrtime(true) - $t0) / 1e9 < 1];
    $a[] = [$adopt(), $mounted(), $ev()];
    proc_terminate($p, 9);
    proc_close($p);
    // ... once it ended: unmounted as ever
    $a[] = [targetUnmount($id, $ctx, false, $why), $why, $mounted(), $ev(), isset($GLOBALS['targetLeft'][$id])];
    // unmounted, the filesystem still held by the server (its /sys/fs/xfs entry stays): not «still mounted» - its own word
    $put(true);
    @mkdir("$tmp/xfs/sdz1", 0700, true);
    $a[] = [$adopt(), $mounted(), $ev()];
    rmdir("$tmp/xfs/sdz1");
    // round 7 (review 6 K4): an umount not done in time that dies at the kill (not left behind) - «hangs» as well, never «stands on it»
    $put(true);
    touch("$tmp/umount-slow");
    $slow = ['mount_wait' => 2] + $ctx;
    $a[] = [targetUnmount($id, $slow, false, $why), $why, $mounted(), $ev(), isset($GLOBALS['targetLeft'][$id])];
    try {
        targetAdoptUnheld($id, 'USB', $slow);
        $a[] = 'on';
    } catch (Problem $p) {
        $a[] = $p->key;
    }
    unlink("$tmp/umount-slow");
    $ev();
    // a read/write mount: written out and unmounted, true and ''
    $put(false);
    $a[] = [targetUnmount($id, $ctx, false, $why), $why, $mounted(), $ev()];
    same('unmount why (round 6, review 5 F5/K1): busy - stays, «stands on it»; a left umount waiting - at once «hangs», nothing started, «does not answer»; '
        . 'it ended - unmounted; unmounted but held - «not let go»; killed at the limit - «hangs», «does not answer» (round 7); read/write - synced, unmounted',
        [[false, 'busy', true, ['umount']], ['target_adopt_held:USB', true, ['umount']],
         [false, 'hangs', true, [], true], ['restore_files_silent:USB', true, []],
         [true, '', false, ['umount'], false],
         ['target_adopt_released:USB', false, ['umount']],
         [false, 'hangs', true, ['umount'], false], 'restore_files_silent',
         [true, '', false, ['sync', 'umount']]], $a);
    $GLOBALS['targetLeft'] = $was;
    $words = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $j = json_decode((string) file_get_contents(OFFICE_WEB . "/lang/$l.json"), true);
        $r = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/restore/lang/$l.json"), true);
        $words[] = [str_contains((string) ($j['errors.target_adopt_released'] ?? ''), '{name}'), str_contains((string) ($r['errors.restore_files_silent'] ?? ''), '{name}')];
    }
    same('unmount why: the words, with the disk\'s name, in every language', array_fill(0, 5, [true, true]), $words);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * Round 6 (review 5 K1, on a real disk): a read/write mount left behind on a disk that hangs. The first reader's click waits the still time once
 * and says «does not answer»; the next clicks say so at once and leave no second sync behind. Answering again: nothing left waiting.
 */
function testUsbFilesRestoreStallOnce(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'blkid')) !== '' || !function_exists('pcntl_fork')) {
        check("usb files stall once: not run here ($no)", true);
        return;
    }
    $x = ufDisk('stallonce', function (string $root, string $server): void {
        ufState($root, 'Shares/Fotos', '2026-12-01_0300', 1, $server, ['a.jpg' => 'a']);
    });
    $mp = (string) $x['mp'];
    $inMounts = fn (): bool => str_contains((string) file_get_contents('/proc/mounts'), " $mp ");
    $left = fn (): int => (int) trim((string) shell_exec('pgrep -af ' . escapeshellarg('[s]ync -f ' . $mp) . ' | wc -l'));
    $pid = null;
    try {
        $GLOBALS['rs']['target_keep'] = 0;
        $GLOBALS['rs']['target_backup_runs'] = false;
        $GLOBALS['rs']['target_ctx']['still'] = 6;
        $GLOBALS['rs']['target_ctx']['look_every'] = 2;
        $devp = (string) realpath("{$x['tmp']}/usb/uuid/" . trim((string) file_get_contents("{$x['tmp']}/uuid")));
        @mkdir($mp, 0700, true);
        $o = trim((string) shell_exec('mount -o rw,noatime ' . escapeshellarg($devp) . ' ' . escapeshellarg($mp) . ' 2>&1'));
        file_put_contents("$mp/dirty", str_repeat('x', 100000));       // something not written out yet
        ($x['hang'])();
        $pid = pcntl_fork();
        if ($pid === 0) {
            $res = [];
            foreach ([1, 2, 3] as $i) {
                $t = hrtime(true);
                try {
                    rsfLook((string) $x['key']);
                    $said = 'read';
                } catch (Throwable $p) {
                    $said = $p instanceof Problem ? $p->key : get_class($p);
                }
                rsfReleaseAll();
                $res[] = [$said, round((hrtime(true) - $t) / 1e9, 1), $inMounts(), $left()];
                file_put_contents("{$x['tmp']}/clicks", json_encode($res));
            }
            posix_kill(getmypid(), 9);
        }
        $t = hrtime(true);
        while (pcntl_waitpid($pid, $s, WNOHANG) === 0 && hrtime(true) - $t < 120e9) {
            usleep(200000);
        }
        $pid = null;
        $c = json_decode((string) @file_get_contents("{$x['tmp']}/clicks"), true) ?: [];
        same('usb files stall once (round 6, review 5 K1): the disk hangs under a read/write mount - each click says «does not answer», the mount stays, one sync left in all',
            ['', ['restore_files_silent', 'restore_files_silent', 'restore_files_silent'], [true, true, true], [1, 1, 1]],
            [$o, array_column($c, 0), array_column($c, 2), array_column($c, 3)], json_encode($c));
        check('usb files stall once: the first click waits the still time, the next ones answer at once', count($c) === 3 && $c[0][1] >= 6 && $c[1][1] < 3 && $c[2][1] < 3, json_encode($c));
        ($x['live_again'])();
        $t = hrtime(true);
        while ($left() > 0 && hrtime(true) - $t < 20e9) {
            usleep(200000);
        }
        same('usb files stall once: answering again - nothing left waiting', 0, $left());
    } finally {
        if ($pid) {
            @posix_kill($pid, 9);
            pcntl_waitpid($pid, $s);
        }
        unset($GLOBALS['rs']['target_ctx']['still'], $GLOBALS['rs']['target_ctx']['look_every']);
        $inMounts() && shell_exec('umount ' . escapeshellarg($mp) . ' 2>&1');
        ($x['stop'])();
    }
}
