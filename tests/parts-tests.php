<?php
declare(strict_types=1);

/*
 * Engine 2.87, a part that isn't there tonight (backup/lib/parts.sh): a dataset locked or not mounted, a pool or disk away.
 * What it belongs to is held instead of backed up without it. backup.sh on a fixture server whose stand-ins keep what the
 * real ones would: `zfs snapshot`/`destroy` a list of snapshots, `mount` a copy of the files, Kopia per source the number of
 * files of each state, the newest KEEP of them - so a test sees what is left of the good states.
 */

/**
 * The server: pool maple (the shares docs, kids with the dataset kids/secret, two, appdata with the dataset appdata/pg - the
 * database pg -, domains, the backup place), pool hazel (the other half of two), disk1 (XFS: plain), one night's clock.
 *   lock(ds[, locked|unmounted]) / unlock(ds)   the dataset not mounted: its folder shows empty
 *   away(base) / back(base)                     the pool or disk isn't there
 *   run([args]) → [exit, output]                a run in the next minute; night() moves to the next day's 03:00
 *   errs() → the last run's error and warning codes with their parts' names; kopia(source) → its states' file counts
 *
 * @return array<string, mixed>
 */
function partsFixture(string $tag, array $o = []): array
{
    $tmp = sys_get_temp_dir() . "/office-tests-parts-$tag-" . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $mnt = "$tmp/mnt";
    $fake = "$tmp/fake";
    $data = isset($o['data']) ? "$mnt/{$o['data']}" : "$tmp/data/unraid-backup";
    $root = "$mnt/addons/UnraidSecretaryOffice/snapshots";
    foreach (["$tmp/bin", "$fake/kopia", "$tmp/aside", "$tmp/boot/config/shares", "$tmp/boot/config/pools", "$tmp/stage", "$mnt/user", $root] as $d) {
        @mkdir($d, 0700, true);
    }
    $put = function (string $f, string $text = '') use ($mnt): void {
        @mkdir(dirname("$mnt/$f"), 0700, true);
        file_put_contents("$mnt/$f", $text !== '' ? $text : "content of $f\n");
    };
    foreach (['maple/docs/a/1', 'maple/docs/b/2', 'maple/docs/3', 'maple/kids/top', 'maple/kids/secret/s1', 'maple/kids/secret/s2',
              'maple/two/m1', 'hazel/two/h1', 'hazel/two/sub/h2', 'maple/appdata/kopia/repository.config', 'maple/appdata/pg/ta', 'maple/appdata/pg/tb',
              'maple/appdata/pg/tc', 'maple/domains/iso', 'maple/UnraidSecretaryOffice/backup/note', 'disk1/plain/p1', 'disk1/plain/p2'] as $f) {
        $put($f);
    }
    foreach (['docs', 'kids', 'two', 'appdata', 'domains', 'UnraidSecretaryOffice', 'plain'] as $n) {
        touch("$tmp/boot/config/shares/$n.cfg");
    }
    foreach (['maple', 'hazel'] as $n) {
        touch("$tmp/boot/config/pools/$n.cfg");
    }
    file_put_contents("$tmp/boot/config/docker.cfg", "DOCKER_ENABLED=\"yes\"\nDOCKER_APP_CONFIG_PATH=\"/mnt/user/appdata/\"\n");
    // one line per dataset as `zfs list` gives it: name, mountpoint, canmount, guid, referenced, keystatus
    $zfs = [];
    foreach (['maple', 'maple/docs', 'maple/kids', 'maple/kids/secret', 'maple/two', 'maple/appdata', 'maple/appdata/pg', 'maple/domains',
              'maple/UnraidSecretaryOffice', 'hazel', 'hazel/two'] as $n) {
        $zfs[$n] = ['mp' => "$mnt/$n", 'can' => 'on', 'guid' => (string) crc32($n), 'key' => '-', 'on' => true];
    }
    $st = (object) ['zfs' => $zfs, 'gone' => [], 'sleep' => [], 'uuid' => [], 'fstype' => [], 'hide' => []];
    // what the stand-ins and the kernel's table say now
    $write = function () use ($st, $fake, $mnt, $tmp): void {
        $mounts = $list = $disks = '';
        foreach ($st->zfs as $n => $z) {
            if (isset($st->gone[explode('/', $n)[0]])) {
                continue;
            }
            $list .= isset($st->hide[$n]) ? '' : "$n\t{$z['mp']}\t{$z['can']}\t{$z['guid']}\t1000\t{$z['key']}\n";
            $mounts .= $z['on'] ? strtr($n, [' ' => '\\040']) . ' ' . strtr($z['mp'], [' ' => '\\040']) . " zfs rw 0 0\n" : '';
        }
        foreach (glob("$mnt/disk[0-9]*") ?: [] as $d) {
            $mounts .= ($dev = '/dev/md' . substr(basename($d), 4) . 'p1') . " $d " . ($st->fstype[basename($d)] ?? 'xfs') . " rw 0 0\n";
            $uuids = ($uuids ?? '') . "$dev " . ($st->uuid[basename($d)] ?? 'uuid-' . basename($d)) . "\n";
        }
        file_put_contents("$fake/blkid", $uuids ?? '');
        foreach (['maple', 'hazel', 'disk1', 'disk2'] as $d) {
            $disks .= "[\"$d\"]\nname=\"$d\"\nid=\"" . (in_array($d, $st->empty ?? [], true) ? '' : "WDC_$d") . "\"\ndevice=\"" . (isset($st->nodev[$d]) ? '' : 'sdx') . "\"\nspundown=\""
                . (isset($st->sleep[$d]) ? 1 : 0) . "\"\nfsStatus=\"" . ($st->fs[$d] ?? 'Mounted') . "\"\n";
        }
        file_put_contents("$fake/zfs.txt", $list);
        file_put_contents("$fake/mounts", $mounts . ($st->mounts ?? '') . "shfs $mnt/user fuse.shfs rw 0 0\n");
        file_put_contents("$fake/disks.ini", $disks);
        file_put_contents("$fake/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\n");
        // the shares as /mnt/user shows them (a link to where they lie, here the first pool or disk)
        exec('rm -f ' . escapeshellarg("$mnt/user") . '/*');
        foreach (['maple', 'hazel', 'birch', 'disk1', 'disk2'] as $b) {
            foreach (glob("$mnt/$b/*", GLOB_ONLYDIR) ?: [] as $s) {
                @symlink($s, "$mnt/user/" . basename($s));
            }
        }
    };
    $ct = fn ($name, $img, $binds) => ['Name' => "/$name", 'Id' => "id-$name", 'Config' => ['Image' => $img, 'Env' => [], 'Labels' => new stdClass()],
        'State' => ['Running' => true], 'HostConfig' => ['NetworkMode' => 'bridge'],
        'Mounts' => array_map(fn ($b) => ['Type' => 'bind', 'Source' => $b[0], 'Destination' => $b[1], 'RW' => true], $binds)];
    file_put_contents("$fake/inspect.json", json_encode([$ct('pg', 'postgres:16', [["$mnt/user/appdata/pg", '/var/lib/postgresql/data']]),
        $ct('kopia', 'kopia', [["$mnt/user/appdata/kopia", '/config'], [$root, '/uso']])]));
    file_put_contents("$tmp/bin/docker", <<<'SH'
#!/bin/bash
case "$1" in
  info|version) echo 29.0; exit 0 ;;
  ps) printf 'id-pg\nid-kopia\n'; exit 0 ;;
  top) printf 'PID UID COMMAND\n7 0 /app/kopia server start\n'; exit 0 ;;
  stop|start) echo "docker $1 ${@: -1}" >>"$FAKE/events"; exit 0 ;;
  inspect)
    shift
    if [[ "$1" == -f ]]; then
      case "$2" in *Mounts*) printf '%s\x1e/uso\x1efalse\x1erslave\n' "$FAKE_ROOT" ;; *Health*) echo "true " ;; *State.Running*) echo true ;; esac
      exit 0
    fi
    [[ "$1" == --format ]] && exit 0
    cat "$FAKE/inspect.json"; exit 0 ;;
  exec)
    shift
    while [[ "$1" == -* ]]; do case "$1" in -u|-e) shift 2 ;; *) shift ;; esac; done
    c="$1"; shift
    case "$1" in
      sh) case "$3" in      # the database: one table per file it finds in its folder
            *pg_dumpall*) echo "dump" >>"$FAKE/events"; for f in "$MNT/maple/appdata/pg"/*; do [[ -f "$f" ]] && echo "CREATE TABLE ${f##*/} (a int);"; done; echo '-- PostgreSQL database cluster dump complete' ;;
            *POSTGRES_USER*) printf postgres ;; *) exit 1 ;; esac; exit 0 ;;
      cat) [[ "$2" == /proc/self/mountinfo ]] || exit 1
           while read -r s t f o r; do [[ "$t" == "$FAKE_ROOT"/* ]] && echo "36 25 0:50 / /uso${t#"$FAKE_ROOT"} ro,relatime - $f $s ro"; done <"$FAKE/mounts"; exit 0 ;;
      kopia)
        shift; [[ "$1" == --no-progress ]] && shift
        case "$1 ${2:-}" in
          "repository status") echo '{"uniqueIDHex":"abababababababababababababababababababababababababababababababab","configFile":"/config/repository.config","storage":{"type":"filesystem"},"clientOptions":{"username":"root","hostname":"kopia"}}' ;;
          "policy list") echo '[]' ;;
          "snapshot list") cat "$FAKE/kopia.json" 2>/dev/null || echo '[]' ;;
          "snapshot create")
            p="${3#/uso/}"; l="$FAKE/kopia/${p//\//_}"
            [[ -f "$FAKE/upload" ]] && bash "$FAKE/upload"      # what happens during an upload
            find "$FAKE_ROOT/$p" -type f | wc -l | tr -d ' ' >>"$l"
            tail -n "${KEEP:-3}" "$l" >"$l.new"; mv "$l.new" "$l" ;;
          --version*) echo "0.23.0 build" ;;
        esac
        exit 0 ;;
    esac
    exit 1 ;;
esac
exit 1
SH);
    file_put_contents("$tmp/bin/zfs", <<<'SH'
#!/bin/bash
case "$1" in
  list) if [[ "$*" == *'-o name,guid '* ]]; then      # snapshots with their guid (named, or all of the named datasets): snapguid's (a copy has the original's), else one of their own
          for a in "$@"; do if [[ "$a" == *@* ]]; then grep -Fx -- "$a" "$FAKE/snaps.txt"; elif [[ "$*" == *' -d 1 '* && "$a" == [a-z]* ]]; then grep "^$a@" "$FAKE/snaps.txt"; fi; done | while IFS= read -r a; do
            g="$(awk -F'\t' -v a="$a" '$1 == a { print $2 }' "$FAKE/snapguid" 2>/dev/null)"; printf '%s\t%s\n' "$a" "${g:-$(cksum <<<"$a" | cut -d' ' -f1)}"; done
        elif [[ "$*" == *'-t snapshot'* ]]; then
          if [[ "$*" == *'-d 1'* ]]; then grep "^${@: -1}@" "$FAKE/snaps.txt"
          elif [[ "$*" == *' -r '* ]]; then grep "^${@: -1}[/@]" "$FAKE/snaps.txt"
          else cat "$FAKE/snaps.txt"; fi
        elif [[ "$*" == *'-o name,mountpoint,canmount,guid'* && -s "$FAKE/zfsfail" ]]; then      # fails as often as zfsfail has lines
          sed -i 1d "$FAKE/zfsfail"; cat "$FAKE/zfserr" >&2 2>/dev/null || echo 'cannot iterate filesystems: I/O error' >&2; exit 1
        elif [[ "$*" == *'-o name,mountpoint,canmount'* ]]; then cut -f1-3 "$FAKE/zfs.txt"
          [[ "$*" == *guid* ]] && exec cat "$FAKE/zfs.txt"
        elif [[ "$*" == *'-t filesystem'* ]]; then cat "$FAKE/zfs.txt"; fi
        exit 0 ;;
  snapshot) shift; printf '%s\n' "$@" | grep @ >>"$FAKE/snaps.txt"; [[ -f "$FAKE/hook" ]] && bash "$FAKE/hook"; exit 0 ;;      # hook: what happens during the run
  destroy) grep -vxF -- "$2" "$FAKE/snaps.txt" >"$FAKE/snaps.new"; mv "$FAKE/snaps.new" "$FAKE/snaps.txt"; exit 0 ;;
esac
exit 0
SH);
    file_put_contents("$tmp/bin/mount", <<<'SH'
#!/bin/bash
# the files are copied to where they are mounted
case "$*" in *--make-*|*remount*) exit 0 ;; esac
t="${@: -1}"; s="${@: -2:1}"; mkdir -p "$t"
if [[ "$*" == *lowerdir=* ]]; then
    l="$*"; l="${l#*lowerdir=}"; l="${l%%[, ]*}"; IFS=: read -r -a from <<<"$l"
elif [[ "$s" == *@* ]]; then grep -Fxq -- "${s%@*}" "$FAKE/nomount" 2>/dev/null && exit 32; from=( "$(awk -F'\t' -v d="${s%@*}" '$1 == d { print $2 }' "$FAKE/zfs.txt")" )
else from=( "$s" ); fi
[[ -s "$FAKE/nobind" && "$*" == *"$(cat "$FAKE/nobind")"* ]] && exit 32      # nothing copied: a mount that fails leaves nothing behind
for f in "${from[@]}"; do [[ -d "$f" ]] && cp -a "$f/." "$t/"; done
printf '%s %s fake ro 0 0\n' "${s// /\\040}" "${t// /\\040}" >>"$FAKE/mounts"
SH);
    file_put_contents("$tmp/bin/umount", <<<'SH'
#!/bin/bash
t="${@: -1}"
T="${t// /\\040}" awk '$2 != ENVIRON["T"]' "$FAKE/mounts" >"$FAKE/mounts.new" && mv "$FAKE/mounts.new" "$FAKE/mounts"
[[ "$t" == "$FAKE_TMP"/?* && -d "$t" ]] && find "$t" -mindepth 1 -delete
exit 0
SH);
    // find: the real one; a path in eio can't be read; what is looked at on a base is noted in finds
    file_put_contents("$tmp/bin/find", str_replace('@REAL@', trim((string) shell_exec('command -v find')), <<<'SH'
#!/bin/bash
printf '%s\n' "$*" >>"$FAKE/finds"
[[ -f "$FAKE/slow" && "$*" == *-quit* && "$*" == *"$(cat "$FAKE/slow")"* ]] && exit 124
if [[ -s "$FAKE/eio" ]]; then
    for a in "$@"; do grep -Fxq -- "$a" "$FAKE/eio" && { echo "find: '$a': Input/output error" >&2; exit 1; }; done
fi
exec @REAL@ "$@"
SH));
    file_put_contents("$tmp/bin/virsh", "#!/bin/bash\nexit 0\n");
    file_put_contents("$tmp/bin/zpool", "#!/bin/bash\n[[ \"\$1 \$2\" == 'status -x' ]] && echo \"pool '\$3' is healthy\"\nexit 0\n");
    file_put_contents("$tmp/bin/df", "#!/bin/bash\n[[ -f \"\$FAKE/df\" && \"\${@: -1}\" == */disk2 ]] && { cat \"\$FAKE/df\"; exit 0; }\nexec /bin/df \"\$@\"\n");
    file_put_contents("$tmp/bin/blkid", "#!/bin/bash\nawk -v d=\"\${@: -1}\" '\$1 == d { print \$2 }' \"\$FAKE/blkid\"\n");
    file_put_contents("$tmp/bin/btrfs", "#!/bin/bash\n[[ \"\$1 \$2\" == 'subvolume snapshot' ]] && mkdir -p \"\${@: -1}\"\n[[ \"\$1 \$2\" == 'subvolume delete' && \"\$3\" == \"\$FAKE_TMP\"/?* ]] && rm -rf \"\$3\"\nexit 0\n");
    file_put_contents("$tmp/bin/mountpoint", "#!/bin/bash\n[[ \"\${@: -1}\" == */user ]]\n");
    file_put_contents("$tmp/bin/notify", "#!/bin/bash\na=\"\$*\"; printf '%s\\n' \"\${a//\$'\\n'/ | }\" >>\"\$FAKE/notify.log\"\n");
    foreach (glob("$tmp/bin/*") as $f) {
        chmod($f, 0755);
    }
    $clock = "$fake/clock";
    testsClock("$tmp/bin", $clock);
    touch("$fake/snaps.txt");
    // UB_ARRAY_LOOK 0.2: the engine's look at the array between its waits for a Kopia upload (backup.sh kopia_one) - an
    // upload of the stand-in ends at once, and the run often still waits out the look's sleep (at 1: a third of a run's
    // time here, 2026-12-12). The array is never stopped in these fixtures; nothing here counts the looks
    $env = ['PATH' => "$tmp/bin:" . getenv('PATH'), 'UB_DATA' => $data, 'UB_MNT' => $mnt, 'UB_BOOT' => "$tmp/boot", 'UB_SHARES_CFG' => "$tmp/boot/config/shares",
            'UB_STAGE' => "$tmp/stage", 'UB_DISKS_INI' => "$fake/disks.ini", 'UB_MOUNTS_FILE' => "$fake/mounts", 'UB_NOTIFY_BIN' => "$tmp/bin/notify",
            'UB_NOTIFY_STAMP' => "$tmp/notify.stamp", 'UB_VAR_INI' => "$fake/var.ini", 'UB_ZFS_WAIT' => '0', 'UB_ZFS_KSTAT' => "$fake/kstat", 'UB_ARRAY_LOOK' => '0.2', 'UB_LIBVIRT' => "$tmp/libvirt",
            'FAKE' => $fake, 'FAKE_ROOT' => $root, 'FAKE_TMP' => $tmp, 'MNT' => $mnt, 'KEEP' => (string) ($o['keep'] ?? 3)];
    @mkdir("$data/state", 0700, true);
    $share = fn (string $n, string $mode, string $more = '') => "[share \"$n\"]\nmode = $mode\nkopia_known = *\n$more";
    $settings = function (string $more = '', array $shares = []) use ($data, $root, $mnt, $share, $o): void {
        $shares += ($o['shares'] ?? []) + ['docs' => 'kopia', 'kids' => 'kopia', 'two' => 'kopia', 'appdata' => 'kopia', 'domains' => 'snapshot', 'plain' => 'kopia', 'UnraidSecretaryOffice' => 'kopia'];
        file_put_contents("$data/settings.ini", "[general]\nserver = Test\nmount_root = $root\nview_root = $mnt/addons/UnraidSecretaryOffice/btrfs-snap\n"
            . "snap_prefix = uso-backup-\ndumps_share = UnraidSecretaryOffice\nmin_free_gb = 0\n" . ($o['general'] ?? '') . '[zfs]' . "\nretention = " . ($o['retention'] ?? '3 0 0')
            . "\n[docker]\nstop = none\nknown = pg\nknown = kopia\n[flash]\nmode = off\n[libvirt]\nmode = off\n[kopia]\nenabled = yes\ncontainer = kopia\nidentity = root@kopia\n"
            . "[dump \"pg\"]\ntype = postgres\n" . implode('', array_map($share, array_keys($shares), $shares)) . $more);
    };
    $settings();
    $write();
    $run = function (string $args = '') use ($env, $clock, $write, $tag): array {
        $write();
        $t = testsClockRun($clock);
        [$code, $out, $err] = runEnv(array_merge(['bash', OFFICE_DIR . '/backup/backup.sh'], $args === '' ? [] : explode(' ', $args)), $env, 120);
        testsClockRan("parts $tag", $out . $err);
        return [$code, $out . $err, date('Ymd-Hi', $t)];
    };
    $status = fn () => json_decode((string) @file_get_contents("$data/state/status.json"), true) ?: [];
    $f = ['tmp' => $tmp, 'mnt' => $mnt, 'data' => $data, 'fake' => $fake, 'clock' => $clock, 'env' => $env, 'st' => $st, 'put' => $put,
          'settings' => $settings, 'write' => $write, 'run' => $run, 'status' => $status,
          // a run traced by bash itself (PS4: the functions it is in) → what parts.sh looked at below $path: every test and command
          'traced' => function (string $path, string $args = '') use ($env, $clock, $write, $tag, $fake, $mnt): array {
              $write();
              testsClockRun($clock);
              @unlink("$fake/trace");
              file_put_contents("$fake/trace.env", "exec 17>>'$fake/trace'; BASH_XTRACEFD=17; PS4='+\${FUNCNAME[*]-}|'; set -x\n");
              [, $o, $e] = runEnv(array_merge(['bash', OFFICE_DIR . '/backup/backup.sh'], $args === '' ? [] : explode(' ', $args)), ['BASH_ENV' => "$fake/trace.env"] + $env, 170);
              testsClockRan("parts $tag", $o . $e);
              $looks = preg_grep('#^\++(?:\S+ )*parts_\w+(?: \S+)*\|(?:\[\[ .*-[a-hkprstuwxGLNOS] |(?:timeout \d+ )?(?:find|stat|ls|cat|du|cp|wc|head|test|readlink|zfs) ).*' . preg_quote("$mnt/$path", '#') . '(?:/|\b)#',
                  @file("$fake/trace", FILE_IGNORE_NEW_LINES) ?: []);
              return [array_values($looks), $o . $e, (string) @filesize("$fake/trace")];
          },
          'night' => fn () => testsClockSet($clock, testsClockNight($clock) - 60),
          'errs' => function () use ($status): array {
              $s = $status();
              $l = array_map(fn ($w) => $w['code'] . (isset($w['params']['part']) ? ' ' . $w['params']['part'] . ': ' . $w['params']['sources'] : (isset($w['params']['parts']) ? ' ' . $w['params']['parts'] : '')),
                  $s['warning_items'] ?? []);
              sort($l);
              return [$s['result'] ?? null, $s['errors'] ?? null, $s['warnings'] ?? null, $l];
          },
          'kopia' => fn (string $s) => implode(' ', @file("$fake/kopia/$s", FILE_IGNORE_NEW_LINES) ?: []),
          'snaps' => fn (string $ds) => count(preg_grep('/^' . preg_quote($ds, '/') . '@/', @file("$fake/snaps.txt", FILE_IGNORE_NEW_LINES) ?: [])),
          'notes' => fn () => json_decode((string) @file_get_contents("$data/state/parts.json"), true) ?: [],
          'held' => fn () => json_decode((string) @file_get_contents("$data/state/parts-held.json"), true)['held'] ?? [],
          'dump' => fn () => substr_count((string) shell_exec('zcat ' . escapeshellarg("$mnt/maple/UnraidSecretaryOffice/backup/apps/pg/db/postgres_pg.sql.gz") . ' 2>/dev/null'), 'CREATE TABLE'),
          'lock' => function (string $ds, string $why = 'locked') use ($st, $tmp): void {
              $st->zfs[$ds]['on'] = false;
              $st->zfs[$ds]['key'] = $why === 'locked' ? 'unavailable' : '-';
              rename($st->zfs[$ds]['mp'], "$tmp/aside/" . strtr($ds, '/', '_'));
              mkdir($st->zfs[$ds]['mp'], 0700);
          },
          'unlock' => function (string $ds) use ($st, $tmp): void {
              exec('rm -rf ' . escapeshellarg($st->zfs[$ds]['mp']));
              rename("$tmp/aside/" . strtr($ds, '/', '_'), $st->zfs[$ds]['mp']);
              $st->zfs[$ds]['on'] = true;
              $st->zfs[$ds]['key'] = '-';
          },
          'away' => function (string $base) use ($st, $mnt, $tmp): void { $st->gone[$base] = 1; rename("$mnt/$base", "$tmp/aside/$base"); },
          'back' => function (string $base) use ($st, $mnt, $tmp): void { unset($st->gone[$base]); rename("$tmp/aside/$base", "$mnt/$base"); }];
    return $f;
}

/** As ZFS has it: where a dataset of its own is mounted, the snapshot of the one above shows an empty folder; a second one can't be
 *  mounted on a snapshot that is mounted there already (seen on 7.4.0) */
function partsMountAsZfs(string $tmp): void
{
    $m = str_replace('t="${@: -1}"; s="${@: -2:1}"; mkdir -p "$t"', 't="${@: -1}"; s="${@: -2:1}"; mkdir -p "$t"; [[ "$s" == *@* ]] && grep -Fq -- " ${t// /\\\\040} " "$FAKE/mounts" && exit 32', (string) file_get_contents("$tmp/bin/mount"));
    file_put_contents("$tmp/bin/mount", str_replace("\nprintf '%s %s fake", "\n" . 'if [[ "$s" == *@* ]]; then while IFS=$\'\t\' read -r d m _; do [[ "$m" == "${from[0]}"/* && -d "$t/${m#"${from[0]}"/}" ]] && find "$t/${m#"${from[0]}"/}" -mindepth 1 -delete; done <"$FAKE/zfs.txt"; fi' . "\nprintf '%s %s fake", $m));
}

/** VMs for the fixture, as virsh names them: name => the path of its one disk below /mnt/user. All shut off */
function partsVms(array $f, array $vms): void
{
    file_put_contents("{$f['tmp']}/bin/virsh", <<<'SH'
#!/bin/bash
case "$1" in
  list) cat "$FAKE/vms" ;;
  domstate) echo "shut off" ;;
  dumpxml) echo "<domain type='kvm'><name>${@: -1}</name></domain>" ;;
  domblklist) printf ' Type   Device   Target   Source\n-------\n file   disk   hdc   %s\n' "$(cat "$FAKE/vm-${@: -1}")" ;;
esac
exit 0
SH);
    file_put_contents("{$f['fake']}/vms", implode("\n", array_keys($vms)) . "\n");
    foreach ($vms as $n => $disk) {
        file_put_contents("{$f['fake']}/vm-$n", "{$f['mnt']}/user/$disk");
    }
}

/** The long test: 40 nights with parts away under a short retention (3 states), then back - the good states are all there,
 *  locally and in Kopia, and the next night is complete. Two faults at once: a share's own dataset locked, half a share's pool
 *  away; a third share goes on all the time. And the database on a locked dataset that «started» on an empty folder */
function testPartsFortyNights(): void
{
    if (posix_getuid() !== 0) {
        check('parts: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('forty', ['shares' => ['kids' => 'snapshot', 'docs' => "kopia\nretention = 9 0 0"]]);       // docs keeps longer than the default of 3
    ['run' => $run, 'errs' => $errs, 'kopia' => $kopia, 'snaps' => $snaps, 'night' => $night, 'dump' => $dump, 'mnt' => $mnt] = $f;
    $out = '';
    for ($i = 0; $i < 5; $i++) {
        $night();
        [, $out] = $run();
    }
    $good = [$kopia('docs'), $kopia('two'), $kopia('plain'), $kopia('appdata'), $snaps('maple/docs'), $snaps('maple/appdata/pg'), $snaps('hazel/two'), $dump()];
    same('parts 40 nights: five good nights - every share whole, three states each (docs five), the dump with its three tables',
        [['ok', 0, 0, []], ['3 3 3', '3 3 3', '2 2 2', '6 6 6', 5, 3, 3, 3]], [$errs(), $good], $out);
    $f['lock']('maple/docs');
    $f['lock']('maple/appdata/pg');
    $f['away']('hazel');
    $res = $left = [];
    $hold = [];
    for ($i = 0; $i < 40; $i++) {
        $night();
        [$code, $out] = $run();
        $res[json_encode([$code, $errs()])] = true;
        $hold[json_encode([$kopia('docs'), $kopia('two'), $kopia('appdata'), $snaps('maple/docs'), $snaps('maple/appdata/pg'), $dump()])] = true;
        $left = array_merge($left, glob("$mnt/maple/docs/{,.}[!.]*", GLOB_BRACE) ?: [], glob("$mnt/maple/appdata/pg/{,.}[!.]*", GLOB_BRACE) ?: []);
    }
    same('parts 40 nights: away - every night the same three errors, naming what isn\'t backed up and the part',
        [json_encode([1, ['errors', 3, 0, ['part_gone hazel: two', 'part_locked maple/appdata/pg: appdata', 'part_locked maple/docs: docs']]])], array_keys($res), $out);
    same('parts 40 nights: … not one state more or less of what is held, locally or in Kopia, and the dump still the good one',
        [json_encode([$good[0], $good[1], $good[3], $good[4], $good[5], 3])], array_keys($hold));
    same('parts 40 nights: … the other shares went on: their own states, thinned as set', [['ok', 'ok'], '2 2 2', 3],
        [(fn ($r) => [$r['kopia']['plain']['result'] ?? null, $r['local']['share:kids']['result'] ?? null])(json_decode((string) @file_get_contents("{$f['data']}/state/results.json"), true)), $kopia('plain'), $snaps('maple/kids')]);
    same('parts 40 nights: … nothing written into the folders where a dataset belongs', [], $left);
    $f['unlock']('maple/docs');
    $f['unlock']('maple/appdata/pg');
    $f['back']('hazel');
    $night();
    [$code, $out] = $run();
    same('parts 40 nights: back - the next night is complete by itself, the good states of before still there', [0, ['ok', 0, 0, []], '3 3 3', '3 3 3', '6 6 6', 3, []],
        [$code, $errs(), $kopia('docs'), $kopia('two'), $kopia('appdata'), $dump(), $f['held']()], $out);
    same('parts 40 nights: … the retention goes on where it stopped: one more snapshot of the dataset that was away, of tonight', [6, true],
        [$snaps('maple/docs'), str_contains((string) file_get_contents("{$f['fake']}/snaps.txt"), 'maple/docs@uso-backup-' . date('Ymd', testsClockNow($f['clock'])))]);
    same('parts 40 nights: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** Every fault one by one: what is held, what is said, what goes on */
function testPartsFaults(): void
{
    if (posix_getuid() !== 0) {
        check('parts faults: backup.sh runs as root only — not run here', true);
        return;
    }
    $pid = '0a0b0c0d';
    $f = partsFixture('faults', ['general' => '']);
    ['run' => $run, 'errs' => $errs, 'kopia' => $kopia, 'snaps' => $snaps, 'status' => $status, 'held' => $held, 'mnt' => $mnt, 'data' => $data, 'tmp' => $tmp, 'fake' => $fake, 'st' => $st] = $f;
    // a partner that should get docs (it doesn't answer - not what this is about: partner_missed is left out)
    @mkdir("$tmp/partners", 0700, true);
    touch("$tmp/partners/$pid.key");
    touch("$tmp/partners/$pid.known");
    file_put_contents("$tmp/bin/ssh", "#!/bin/bash\nexit 255\n");
    chmod("$tmp/bin/ssh", 0755);
    $results = fn () => json_decode((string) @file_get_contents("$data/state/results.json"), true) ?: [];
    $run();
    [, $out] = $run();
    same('parts: two good runs', ['ok', 0, 0, []], $errs(), $out);
    $n = $f['notes']();
    same('parts: the notes - per share the pools and disks with a file of it, what it is (the pool\'s guid, the disk\'s UUID), some of its files',
        [1, ['hazel', 'maple'], ['n' => 2, 'g' => (string) crc32('hazel/two'), 'id' => (string) crc32('hazel'), 's' => ['h1', 'sub/h2']], ['n' => 2, 'g' => '', 'id' => 'uuid-disk1', 's' => ['p1', 'p2']], ['maple'], '0600'],
        [$n['v'] ?? null, (function ($k) { sort($k); return $k; })(array_keys($n['shares']['two']['on'] ?? [])), $n['shares']['two']['on']['hazel'] ?? null, $n['shares']['plain']['on']['disk1'] ?? null, $n['paths']['appdata/pg'] ?? null,
         substr(sprintf('%o', fileperms("$data/state/parts.json")), -4)]);

    // a dataset inside a share, locked: the share is held (half of it would look like deleted files), the part that is here still snapshotted
    $f['lock']('maple/kids/secret');
    $before = [$snaps('maple/kids/secret'), $snaps('maple/kids'), $kopia('kids')];
    [$code, $out] = $run();
    same('parts locked child: the run ends with one error that names the share and the dataset; the others went on',
        [1, ['errors', 1, 0, ['part_locked maple/kids/secret: kids']], [$before[0], $before[1] + 1, $before[2]], '3 3 3', '2 2 2'],
        [$code, $errs(), [$snaps('maple/kids/secret'), $snaps('maple/kids'), $kopia('kids')], $kopia('docs'), $kopia('plain')], $out);
    $key = 'ds:' . crc32('maple/kids/secret');
    same('parts locked child: the page\'s file - key, why, the dataset, what isn\'t backed up, the rows, the click offered',
        [['key' => $key, 'kind' => 'ds', 'why' => 'locked', 'name' => 'maple/kids/secret', 'accept' => true, 'sources' => ['kids'], 'rows' => ['share:kids']]], $held());
    $s = $status();
    same('parts locked child: status.json and results.json - skipped, why part_missing; never failed, never planned',
        [['kids'], ['kids' => 'part_missing'], false, 'skipped:part_missing', 'skipped:part_missing'],
        [$s['kopia']['skipped'] ?? null, $s['kopia']['skipped_why'] ?? null, in_array('kids', $s['kopia']['planned'] ?? [], true),
         ($results()['local']['share:kids']['result'] ?? '') . ':' . ($results()['local']['share:kids']['code'] ?? ''), ($results()['kopia']['kids']['result'] ?? '') . ':' . ($results()['kopia']['kids']['code'] ?? '')]);
    check('parts locked child: results.json keeps the time of its last good copy', ($results()['kopia']['kids']['good'] ?? 0) > 0 && $results()['kopia']['kids']['good'] < $s['started'], json_encode($results()['kopia']['kids'] ?? null));
    check('parts locked child: the notification names it', str_contains((string) file_get_contents("$fake/notify.log"), 'maple/kids/secret'), (string) file_get_contents("$fake/notify.log"));
    // the notification's short words, cut at 80 bytes: the cause first, in every language
    $many = 'Dokumente, Familienfilme, Fotos, Musik, Nextcloud, Projekte, Rechnungen, Steuern';
    $lost = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        foreach (['gone', 'locked', 'unmounted', 'unreadable', 'covered'] as $w) {
            [, $o, $e] = runEnv(['bash', '-c', 'source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; ub_notify_lang() { echo ' . $l . "; }; err_code part_$w x 'sources=$many' part=cache key=base:cache" . ($w === 'covered' ? ' over=birch' : '') . " >/dev/null; ub_run_items; echo \"\$UB_ITEMS_DESC\""], $f['env'], 60);
            if (!preg_match('/^cache .*Dokumente.*…$/u', trim($o))) {
                $lost[] = "$l $w: $o$e";
            }
        }
    }
    same('parts notification: the part that is missing stands first, a long list of shares is what gets cut', [], $lost);
    $f['unlock']('maple/kids/secret');
    [$code, $out] = $run();
    same('parts locked child: unlocked and mounted - the next run goes on by itself, nothing held any more', [0, ['ok', 0, 0, []], '3 3 3', []], [$code, $errs(), $kopia('kids'), $held()], $out);

    // the share's own dataset not mounted (the key isn't the cause), the share goes to a partner too
    $f['settings']("[partner \"$pid\"]\nname = vault\naddress = 10.0.0.9\n");
    file_put_contents("$data/settings.ini", str_replace("[share \"docs\"]\nmode = kopia\n", "[share \"docs\"]\nmode = kopia\npartner = $pid\n", (string) file_get_contents("$data/settings.ini")));
    $f['lock']('maple/docs', 'unmounted');
    $f['env']['UB_PARTNER_DIR'] = "$tmp/partners";
    testsClockRun($f['clock']);
    $f['write']();
    [$code, $o, $e] = runEnv(['bash', OFFICE_DIR . '/backup/backup.sh'], $f['env'], 120);
    same('parts unmounted: not mounted is said as such, the partner keeps what it has (part_missing)', [1, ['part_unmounted maple/docs: docs'], [['id' => $pid, 'unit' => 'share:docs', 'why' => 'part_missing']]],
        [$code, array_values(array_filter($errs()[3], fn ($c) => !str_starts_with($c, 'partner_'))), $status()['partner']['skipped'] ?? null], $o . $e);
    same('parts unmounted: nothing in the folder where the dataset belongs', [], array_values(array_diff(scandir("$mnt/maple/docs"), ['.', '..'])));
    $f['unlock']('maple/docs');
    $f['settings']();

    // a pool away; also when it was taken out of Unraid (its pool config gone): the last run still found files on it
    $run();
    $f['away']('hazel');
    $k = $kopia('two');
    [, $out] = $run();
    same('parts pool away: the share with a part on it is held', [['errors', 1, 0, ['part_gone hazel: two']], $k], [$errs(), $kopia('two')], $out);
    unlink("$tmp/boot/config/pools/hazel.cfg");
    [, $out] = $run();
    same('parts pool away: taken out of Unraid too - held until it is said that this was meant so', [['errors', 1, 0, ['part_gone hazel: two']], $k], [$errs(), $kopia('two')], $out);
    touch("$tmp/boot/config/pools/hazel.cfg");
    $f['back']('hazel');

    // a disk away: the only place of plain - the whole share is away, and still a share
    $f['away']('disk1');
    $k = $kopia('plain');
    [, $out] = $run();
    same('parts disk away: the share that lay only there is held, not «gone»', [['errors', 1, 0, ['part_gone disk1: plain']], $k, ['plain' => 'part_missing']],
        [$errs(), $kopia('plain'), $status()['kopia']['skipped_why'] ?? null], $out);
    $f['back']('disk1');

    // there, but it can't be read (a failing disk, a suspended file system)
    $run();
    file_put_contents("$fake/eio", "$mnt/hazel/two\n$mnt/hazel\n");
    $k = $kopia('two');
    [, $out] = $run();
    same('parts unreadable: a pool that is mounted and can\'t be read', [['errors', 1, 0, ['part_unreadable hazel: two']], $k], [$errs(), $kopia('two')], $out);
    $acc = fn () => json_decode(trim($run('--part-accept=base:hazel')[1]), true);
    same('parts unreadable: nobody means a read error - no click, and refused if asked all the same', [false, ['ok' => false, 'why' => 'unreadable']], [$held()[0]['accept'] ?? null, $acc()]);
    [, $out] = $run();
    same('parts unreadable: … still held the next night', [['errors', 1, 0, ['part_unreadable hazel: two']], $k], [$errs(), $kopia('two')], $out);
    unlink("$fake/eio");
    [, $out] = $run();
    same('parts unreadable: readable again - the next run goes on', ['ok', 0, 0, []], $errs(), $out);

    // the disk is there, its file system can't be mounted (Unraid: «Unmountable»): the same; the disk taken out: gone, with the click
    $f['away']('hazel');
    $st->fs = ['hazel' => 'Unmountable: Unsupported or no file system'];
    [, $out] = $run();
    same('parts unmountable: the disk is there and can\'t be mounted - said as unreadable, no click', [['errors', 1, 0, ['part_unreadable hazel: two']], false], [$errs(), $held()[0]['accept'] ?? null], $out);
    $st->nodev = ['hazel' => 1];
    [, $out] = $run();
    same('parts unmountable: … the disk itself not there - gone, with the click', [['errors', 1, 0, ['part_gone hazel: two']], true], [$errs(), $held()[0]['accept'] ?? null], $out);
    $st->fs = $st->nodev = [];
    $f['back']('hazel');
    $run();

    // an app with a source of its own: only the app is held, its share goes on (it doesn't hold the app's folder)
    $f['settings']("[app \"pg\"]\nkopia = yes\nfolder = appdata/pg\n");
    $run();
    [, $out] = $run();
    $k = $kopia('.apps_pg');
    check('parts app: its own source is there (the fixture)', $k !== '' && !str_contains($k, '0'), json_encode($errs()) . $out);
    $n0 = substr_count((string) @file_get_contents("$fake/events"), "dump\n");
    $f['lock']('maple/appdata/pg');
    [, $out] = $run();
    same('parts app: only the app is held, its share and all others went on', [['errors', 1, 0, ['part_locked maple/appdata/pg: pg']], ['app:pg' => 'part_missing'], $k, ['app:pg']],
        [$errs(), $status()['kopia']['skipped_why'] ?? null, $kopia('.apps_pg'), $held()[0]['rows'] ?? null], $out);
    $man = json_decode((string) @file_get_contents("$mnt/maple/UnraidSecretaryOffice/backup/apps/pg/manifest.json"), true);
    same('parts database: started on the empty folder it isn\'t dumped - the good dump and the whole package stay as they were', [$n0, 3, true, ['errors']],
        [substr_count((string) @file_get_contents("$fake/events"), "dump\n"), $f['dump'](), ($man['run'] ?? '') !== ($status()['run'] ?? '') && ($man['result'] ?? '') === 'ok',
         array_values(array_column(array_filter($status()['packages']['list'] ?? [], fn ($p) => $p['name'] === 'pg'), 'result'))], $out);
    $f['unlock']('maple/appdata/pg');
    [, $out] = $run();
    same('parts database: back - dumped again, its three tables', [['ok', 0, 0, []], $n0 + 1, 3], [$errs(), substr_count((string) @file_get_contents("$fake/events"), "dump\n"), $f['dump']()], $out);
    $f['settings']();

    // an app whose folder is a locked dataset: its package isn't written inside (the mount would hide it)
    $ins = json_decode((string) file_get_contents("$fake/inspect.json"));
    $ins[] = ['Name' => '/web', 'Id' => 'id-web', 'Config' => ['Image' => 'nginx', 'Env' => [], 'Labels' => new stdClass()], 'State' => ['Running' => true], 'HostConfig' => ['NetworkMode' => 'bridge'],
              'Mounts' => [['Type' => 'bind', 'Source' => "$mnt/user/appdata/web", 'Destination' => '/config', 'RW' => true]]];
    file_put_contents("$fake/inspect.json", json_encode($ins));
    $f['put']('maple/appdata/web/conf');
    $st->zfs['maple/appdata/web'] = ['mp' => "$mnt/maple/appdata/web", 'can' => 'on', 'guid' => '4711', 'key' => '-', 'on' => true];
    $f['settings']("[app \"web\"]\nkopia = yes\nfolder = appdata/web\n");
    $run();
    $inside = is_file("$mnt/maple/appdata/web/.uso-backup/manifest.json");
    $f['lock']('maple/appdata/web');
    [, $out] = $run();
    same('parts never below: the app\'s package lay inside its folder; its dataset locked - nothing in the empty folder', [true, ['part_locked maple/appdata/web: web'], []],
        [$inside, $errs()[3], array_values(array_diff(scandir("$mnt/maple/appdata/web"), ['.', '..']))], $out);
    $run('--part-accept=ds:4711');
    [, $out] = $run();
    same('parts never below: … also when that is intended and the app\'s package is made anew', ['ok', []], [$errs()[0], array_values(array_diff(scandir("$mnt/maple/appdata/web"), ['.', '..']))], $out);
    $f['unlock']('maple/appdata/web');
    array_pop($ins);
    file_put_contents("$fake/inspect.json", json_encode($ins));
    $f['settings']();
    $run();

    // the check (no run) says the same as an error of its own - never as «changed since the setup»: there is nothing to apply
    $f['settings']('', ['two' => "kopia\nlocations = hazel, maple", 'plain' => "kopia\nmethod = live"]);
    $run();
    $drift = fn () => array_map(fn ($d) => "{$d['level']} {$d['code']}", json_decode((string) @file_get_contents("$data/state/drift.json"), true)['items'] ?? []);
    @unlink("$fake/notify.log");
    $run('--check');
    $base = $drift();
    $told = (string) @file_get_contents("$fake/notify.log");         // the stand-in's Kopia has no policies: one warning, every time
    same('parts check: (nothing missing: only that Kopia has no policies)', ['warn kopia_policy_differs'], array_values(preg_grep('/^info /', $base, PREG_GREP_INVERT)));
    $f['lock']('maple/docs');
    $f['lock']('maple/appdata/pg');
    $f['lock']('maple/UnraidSecretaryOffice');
    $f['away']('hazel');
    $f['away']('disk1');
    @unlink("$fake/notify.log");
    [, $out] = $run('--check');
    same('parts check: five parts missing (the backup place too) - five errors of the check, nothing new in the list «changed since the setup», not a word more sent as «setup out of date»',
        [['errors', 5, ['part_gone disk1: plain', 'part_gone hazel: two', 'part_locked maple/UnraidSecretaryOffice: UnraidSecretaryOffice', 'part_locked maple/appdata/pg: appdata', 'part_locked maple/docs: docs']], [], $told, 5],
        [(fn ($e) => [$e[0], $e[1], $e[3]])($errs()), array_values(array_diff($drift(), $base)), (string) @file_get_contents("$fake/notify.log"), count($held())], $out);
    foreach (['maple/docs', 'maple/appdata/pg', 'maple/UnraidSecretaryOffice'] as $n) {
        $f['unlock']($n);
    }
    $f['back']('hazel');
    $f['back']('disk1');
    [, $out] = $run('--check');
    same('parts check: all back - the page\'s file empty without a run', [[], $base], [$held(), $drift()], $out);
    $f['settings']();

    // the backup place's own dataset: the run ends before anything is stopped, nothing is written into the empty folder
    $f['lock']('maple/UnraidSecretaryOffice');
    @unlink("$fake/events");
    [$code, $out] = $run();
    $s = $status();
    same('parts place: the run ends with its own code, before anything was stopped or snapshotted; nothing in the empty folder',
        [1, 'failed', 'place_part_missing', ['share' => 'UnraidSecretaryOffice', 'part' => 'maple/UnraidSecretaryOffice'], '', []],
        [$code, $s['result'] ?? null, $s['message'] ?? null, $s['message_params'] ?? null,
         (string) @file_get_contents("$fake/events"), array_values(array_diff(scandir("$mnt/maple/UnraidSecretaryOffice"), ['.', '..']))], $out);
    $key = 'ds:' . crc32('maple/UnraidSecretaryOffice');
    [, $out] = $run("--part-accept=$key");
    same('parts place: the empty folder is never made the place by a click', [false, ['ok' => false, 'why' => 'place']], [$held()[0]['accept'] ?? null, json_decode(trim($out), true)]);
    $f['unlock']('maple/UnraidSecretaryOffice');
    [, $out] = $run();
    same('parts place: back - the next run goes on', ['ok', 0, 0, []], $errs(), $out);
    same('parts faults: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));

    // the engine's own data folder on a dataset that isn't mounted: no run, one notification, nothing written below
    $f = partsFixture('data', ['data' => 'maple/appdata/office/unraid-backup']);
    $f['st']->zfs['maple/appdata/office'] = ['mp' => "{$f['mnt']}/maple/appdata/office", 'can' => 'on', 'guid' => '77', 'key' => '-', 'on' => true];
    $f['lock']('maple/appdata/office');
    [$code, $out] = $f['run']();
    same('parts data folder: below a dataset that isn\'t mounted - no run, nothing written there, said by a notification', [1, [], true],
        [$code, array_values(array_diff(scandir("{$f['mnt']}/maple/appdata/office"), ['.', '..'])), str_contains((string) @file_get_contents("{$f['fake']}/notify.log"), 'maple/appdata/office')], $out);
    // an old copy of the share on another pool that stays unmounted: nothing to wait for (a first setup there)
    $f['unlock']('maple/appdata/office');
    $f['st']->zfs['hazel/appdata'] = ['mp' => "{$f['mnt']}/hazel/appdata", 'can' => 'on', 'guid' => '78', 'key' => '-', 'on' => false];
    @unlink("{$f['data']}/settings.ini");
    @mkdir("{$f['mnt']}/hazel/appdata", 0700);
    $f['write']();
    $dirs = 'export UB_DATA="$MNT/user/appdata/office/unraid-backup"; source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; ub_data_dirs >/dev/null 2>&1; echo "rc=$?"';
    [, $a] = runEnv(['bash', '-c', $dirs], $f['env'], 30);
    $f['lock']('maple/appdata/office');
    $f['write']();
    [, $b] = runEnv(['bash', '-c', $dirs], $f['env'], 30);
    same('parts data folder: by /mnt/user - refused only where its own dataset is the one not mounted, not for an unmounted old copy of the share elsewhere', ['rc=0', 'rc=1', []],
        [trim($a), trim($b), array_values(array_diff(scandir("{$f['mnt']}/maple/appdata/office"), ['.', '..']))]);
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** What is no fault must never stop a backup: every honest change, one by one - the run stays ok and backs up what is there */
function testPartsNotStopped(): void
{
    if (posix_getuid() !== 0) {
        check('parts not stopped: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('honest');
    ['run' => $run, 'errs' => $errs, 'kopia' => $kopia, 'mnt' => $mnt, 'data' => $data, 'tmp' => $tmp, 'st' => $st, 'notes' => $notes, 'put' => $put] = $f;
    $last = fn (string $s) => (string) (array_slice(explode(' ', $kopia($s)), -1)[0] ?? '');
    $rm = fn (string $p) => exec('rm -rf ' . escapeshellarg("$mnt/$p"));
    $ok = ['ok', 0, 0, []];
    $drop = function (string $ds) use ($st): void { unset($st->zfs[$ds]); };
    // the first run after an update from an engine without notes: everything is there - nothing held, the notes written
    [, $out] = $run();
    same('not stopped: the first run after the update', [$ok, true, []], [$errs(), isset($notes()['shares']['two']['on']['hazel']), $f['held']()], $out);
    // a share really emptied by its user: the pool and the dataset are there
    $rm('maple/docs/a'); $rm('maple/docs/b'); $rm('maple/docs/3');
    [, $out] = $run();
    same('not stopped: a share emptied - its empty state is a state like any other', [$ok, '0'], [$errs(), $last('docs')], $out);
    $put('maple/docs/new');
    // a dataset in a share destroyed; another renamed
    $rm('maple/appdata/pg');
    @mkdir("$mnt/maple/appdata/pg", 0700);
    $put('maple/appdata/pg/ta');
    $drop('maple/appdata/pg');
    rename("$mnt/maple/kids/secret", "$mnt/maple/kids/hidden");
    $st->zfs['maple/kids/hidden'] = ['mp' => "$mnt/maple/kids/hidden"] + $st->zfs['maple/kids/secret'];
    $drop('maple/kids/secret');
    [, $out] = $run();
    same('not stopped: a dataset destroyed, one renamed', [$ok, '3'], [$errs(), $last('kids')], $out);
    // ... and one unmounted that never was backed up, a container (canmount=off), one the setup leaves out, one in a share that isn't backed up
    $new = fn (string $n, array $m) => $st->zfs[$n] = $m + ['mp' => "$mnt/$n", 'can' => 'on', 'guid' => (string) crc32($n), 'key' => 'unavailable', 'on' => false];
    $new('maple/kids/fresh', []);
    $new('maple/kids/box', ['can' => 'off']);
    $new('maple/kids/legacy', ['mp' => 'legacy']);
    @mkdir("$mnt/maple/kids/fresh", 0700);
    file_put_contents("{$f['fake']}/snaps.txt", "maple/kids/box@uso-backup-20261201-0300\n", FILE_APPEND);              // a container, with snapshots of before
    [, $out] = $run();
    same('not stopped: a locked dataset never backed up before, a container (canmount=off), one without a place below /mnt', [$ok, '3'], [$errs(), $last('kids')], $out);
    foreach (['fresh', 'box', 'legacy'] as $n) {
        $drop("maple/kids/$n");
    }
    $new('maple/docs/out', []);
    @mkdir("$mnt/maple/docs/out", 0700);
    file_put_contents("{$f['fake']}/snaps.txt", "maple/docs/out@uso-backup-20261201-0300\n", FILE_APPEND);       // left out since: it was backed up once
    $f['settings']('', ['domains' => 'off']);
    file_put_contents("$data/settings.ini", str_replace("[share \"docs\"]\nmode = kopia\n", "[share \"docs\"]\nmode = kopia\nexclude_dataset = maple/docs/out\n", (string) file_get_contents("$data/settings.ini")));
    $f['lock']('maple/domains');
    [, $out] = $run();
    same('not stopped: a locked dataset the setup leaves out, a locked share that isn\'t backed up', $ok, $errs(), $out);
    $f['unlock']('maple/domains');
    $drop('maple/docs/out');
    $f['settings']();
    $run();
    // moved, the proper way: everything that lay on hazel lies on maple now, a run sees hazel without files, then it is taken out
    rename("$mnt/hazel/two/h1", "$mnt/maple/two/h1");
    rename("$mnt/hazel/two/sub", "$mnt/maple/two/sub");
    $run();
    $f['away']('hazel');
    @unlink("$tmp/boot/config/pools/hazel.cfg");
    [, $out] = $run();
    same('not stopped: a share moved to another pool, the old pool taken out after a run - the share is whole', [$ok, '3'], [$errs(), $last('two')], $out);
    same('not stopped: … the old pool is out of the notes', ['maple'], array_keys($notes()['shares']['two']['on'] ?? []));
    rename("$tmp/aside/hazel", "$tmp/aside/hazel-old");
    // the mover emptied the pool: there without files - and gone later, when no file was on it any more
    $put('hazel/two/fresh');
    unset($st->gone['hazel']);
    touch("$tmp/boot/config/pools/hazel.cfg");
    $run();
    same('not stopped: (a file on the pool again: noted)', true, isset($notes()['shares']['two']['on']['hazel']));
    rename("$mnt/hazel/two/fresh", "$mnt/maple/two/fresh");
    [, $out] = $run();
    $a = [$errs(), isset($notes()['shares']['two']['on']['hazel'])];
    $f['away']('hazel');
    [, $out2] = $run();
    same('not stopped: the mover emptied the pool; the empty pool gone the next day', [[$ok, false], $ok, '4'], [$a, $errs(), $last('two')], $out . $out2);
    $f['back']('hazel');
    // a pool renamed: the same datasets under another name
    $put('hazel/two/r1');
    $run();
    rename("$mnt/hazel", "$mnt/birch");
    foreach (['hazel', 'hazel/two'] as $n) {
        $b = 'birch' . substr($n, 5);
        $st->zfs[$b] = ['mp' => "$mnt/$b"] + $st->zfs[$n];
        $drop($n);
    }
    file_put_contents("$mnt/birch/two/r1", 'written to since: only the dataset\'s guid tells');
    [, $out] = $run();
    same('not stopped: a pool renamed', [$ok, '5'], [$errs(), $last('two')], $out);
    // an array disk replaced by a larger one: the same slot, the same files
    $run();
    exec('cp -a ' . escapeshellarg("$mnt/disk1") . ' ' . escapeshellarg("$mnt/disk1.new") . ' && rm -rf ' . escapeshellarg("$mnt/disk1") . ' && mv ' . escapeshellarg("$mnt/disk1.new") . ' ' . escapeshellarg("$mnt/disk1"));
    [, $out] = $run();
    same('not stopped: a disk replaced', [$ok, '2'], [$errs(), $last('plain')], $out);
    // its files on another disk, the old one taken out the same day: one click, then the whole share from there
    rename("$mnt/disk1", "$mnt/disk2");
    [, $out] = $run();
    $a = $errs();
    $run('--part-accept=base:disk1');
    [, $out2] = $run();
    same('not stopped: a disk\'s files on another disk the same day - held once, after the click the whole share', [['errors', 1, 0, ['part_gone disk1: plain']], $ok, '2', ['disk2']],
        [$a, $errs(), $last('plain'), array_keys($notes()['shares']['plain']['on'] ?? [])], $out . $out2);

    // --- another server: settings.ini and the notes of an old one, a pool not here. A rescue looks like it: held, one click
    $f['away']('birch');
    [, $out] = $run();
    $a = $errs();
    $run('--part-accept=base:birch');
    [, $out2] = $run();
    same('new server: a pool the old one had isn\'t here - held until the click, then on with what is here', [['errors', 1, 0, ['part_gone birch: two']], $ok, '4', []],
        [$a, $errs(), $last('two'), $f['held']()], $out . $out2);
    $f['back']('birch');
    [, $out] = $run();
    same('new server: everything the notes name is here too - not a word', $ok, $errs(), $out);
    same('not stopped: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** In doubt it is held; a disk that sleeps isn't woken to look; without notes settings.ini and the snapshots decide */
function testPartsDoubt(): void
{
    if (posix_getuid() !== 0) {
        check('parts doubt: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('doubt', ['general' => "asleep_pools = skip\n"]);
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'data' => $data, 'tmp' => $tmp, 'fake' => $fake, 'st' => $st, 'notes' => $notes] = $f;
    $held = ['errors', 1, 0, ['part_gone hazel: two']];
    $run();
    // some of its files lie elsewhere now: a mover stopped half-way, a restore going on - all the same files would look like it too
    $one = fn (string $share, string $n) => $f['put']("hazel/$share/Movies/$n");
    foreach (['a', 'b', 'c', 'd'] as $n) {
        $one('films', $n);
    }
    $st->zfs['hazel/films'] = ['mp' => "$mnt/hazel/films", 'can' => 'on', 'guid' => '4242', 'key' => '-', 'on' => true];
    $f['settings']("[share \"films\"]\nmode = kopia\nkopia_known = *\n");
    $run();
    [, $out] = $run();
    same('doubt: (films, four in one folder on hazel)', [['ok', 0, 0, []], '4 4'], [$errs(), $f['kopia']('films')], $out);
    $f['away']('hazel');
    $k = $f['kopia']('films');
    $both = ['errors', 1, 0, ['part_gone hazel: films, two']];
    foreach ([['a'], ['b', 'c'], ['d']] as $step) {
        foreach ($step as $n) {
            exec('mkdir -p ' . escapeshellarg("$mnt/maple/films/Movies") . ' && cp -a ' . escapeshellarg("$tmp/aside/hazel/films/Movies/$n") . ' ' . escapeshellarg("$mnt/maple/films/Movies/$n"));
        }
        [, $out] = $run();
        same('doubt: its pool away, files of it on another one now (with ' . end($step) . ') - held, not one state with fewer files', [$both, $k], [$errs(), $f['kopia']('films')], $out);
    }
    exec('rm -rf ' . escapeshellarg("$mnt/maple/films"));
    $f['back']('hazel');
    // the same with a locked dataset, restored into its empty folder
    $k = $f['kopia']('kids');
    $f['lock']('maple/kids/secret');
    exec('cp -a ' . escapeshellarg("$tmp/aside/maple_kids_secret/s1") . ' ' . escapeshellarg("$mnt/maple/kids/secret/s1"));
    [, $out] = $run();
    $a = $errs();
    [, $out2] = $run();
    same('doubt: a locked dataset, a file of it restored into the empty folder - held, every night', [$x = ['errors', 1, 0, ['part_locked maple/kids/secret: kids']], $x, $k], [$a, $errs(), $f['kopia']('kids')], $out . $out2);
    $f['unlock']('maple/kids/secret');
    unset($st->zfs['hazel/films']);
    exec('rm -rf ' . escapeshellarg("$mnt/hazel/films"));
    $f['settings']();
    $run();
    // a pool that sleeps through the run (left out): what was noted of it stays, nothing on it is looked at
    $n0 = $notes()['shares']['two']['on']['hazel'] ?? null;
    $st->sleep['hazel'] = 1;
    file_put_contents("$mnt/hazel/two/more", 'x');
    @unlink("$fake/finds");
    [, $out] = $run();
    same('asleep: a pool left out - its notes stay as they were, no find on it, no error', [true, $n0, [], 0],
        [$n0 !== null, $notes()['shares']['two']['on']['hazel'] ?? null, array_values(preg_grep('#/hazel/two#', @file("$fake/finds", FILE_IGNORE_NEW_LINES) ?: [])), $errs()[1]], $out);
    unset($st->sleep['hazel']);

    // the first run after the update, without notes: settings.ini's locations, as long as Unraid has the pool or disk assigned
    $loc = fn (string $l) => file_put_contents("$data/settings.ini", str_replace("[share \"two\"]\nmode = kopia\n", "[share \"two\"]\nmode = kopia\nlocations = $l\n", (string) file_get_contents("$data/settings.ini")));
    $loc('maple, hazel');
    unlink("$data/state/parts.json");
    $f['away']('hazel');
    [, $out] = $run();
    same('no notes yet: a pool settings.ini names, still assigned in Unraid, isn\'t there - held', $held, $errs(), $out);
    [, $out] = $run();
    same('no notes yet: … and still the next night (the notes it wrote know it)', $held, $errs(), $out);
    unlink("$data/state/parts.json");
    unlink("$tmp/boot/config/pools/hazel.cfg");
    [, $out] = $run();
    same('no notes yet: taken out of Unraid before the update - not held', ['ok', 0, 0, []], $errs(), $out);
    touch("$tmp/boot/config/pools/hazel.cfg");
    $f['back']('hazel');
    $run();
    unlink("$data/state/parts.json");
    $f['lock']('maple/kids/secret');
    [, $out] = $run();
    same('no notes yet: a locked dataset with the engine\'s own snapshots on it - held', ['errors', 1, 0, ['part_locked maple/kids/secret: kids']], $errs(), $out);
    // a damaged notes file is none; a newer version's too - never a stop
    file_put_contents("$data/state/parts.json", '{"v": 1, "shares": {"two": {"on": {"hazel"');
    $f['unlock']('maple/kids/secret');
    [$code, $out] = $run();
    $a = [$code, $errs()];
    file_put_contents("$data/state/parts.json", json_encode(['v' => 2, 'shares' => ['two' => ['on' => ['ghost' => ['n' => 1]]]]]));
    [$code, $out2] = $run();
    same('notes: a damaged file, one of another version - as if there were none, written anew', [[0, ['ok', 0, 0, []]], [0, ['ok', 0, 0, []]], 1],
        [$a, [$code, $errs()], $notes()['v'] ?? null], $out . $out2);
    // a dry run says it and writes nothing
    $f['away']('hazel');
    $m = md5_file("$data/state/parts.json");
    [$code, $out] = $run('--dry-run');
    same('dry run: says what is missing, writes neither the notes nor the page\'s file', [true, $m, false],
        [str_contains($out, 'hazel is missing, and files of these were on it: two.'), md5_file("$data/state/parts.json"), is_file("$data/state/parts-held.json")], $out);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** «That's intended»: one click and the backup goes on without the part - until it is there again */
function testPartsAccept(): void
{
    if (posix_getuid() !== 0) {
        check('parts accept: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('accept');
    ['run' => $run, 'errs' => $errs, 'data' => $data, 'tmp' => $tmp, 'held' => $held, 'notes' => $notes, 'kopia' => $kopia] = $f;
    $acc = function (string $key) use ($run): ?array {
        [, $out] = $run("--part-accept=$key");
        return json_decode(trim($out), true);
    };
    $ok = ['ok', 0, 0, []];
    $run();
    same('accept: nothing is missing - refused, nothing noted', ['ok' => false, 'why' => 'not_missing'], $acc('base:hazel'));
    // the part is back, the share isn't backed up any more: the click (or the page's own look) clears the page's file, no run needed
    $look = fn () => json_decode(trim($run('--part-look')[1]), true);
    $f['away']('hazel');
    $f['lock']('maple/kids/secret');
    $run();
    $n0 = [file_get_contents("$data/state/parts.json"), $f['status']()['run'] ?? null];
    same('back: nothing changed - the look leaves the page\'s file alone', [['ok' => true, 'held' => 2, 'solved' => 0], 2], [$look(), count($held())]);
    $f['unlock']('maple/kids/secret');
    same('back: unlocked - the look takes it out of the page\'s file, the pool stays', [['ok' => true, 'held' => 1, 'solved' => 1], ['base:hazel']], [$look(), array_column($held(), 'key')]);
    $f['lock']('maple/docs');
    same('back: … what is missing only since then waits for a run or the check', [['ok' => true, 'held' => 1, 'solved' => 0], ['base:hazel']], [$look(), array_column($held(), 'key')]);
    $f['unlock']('maple/docs');
    $f['back']('hazel');
    same('back: a click on what is back - nothing to accept, and the page\'s file is empty', [['ok' => false, 'why' => 'not_missing'], [], false], [$acc('base:hazel'), $held(), is_file("$data/state/parts-held.json")]);
    same('back: … neither a run nor the notes were touched', $n0, [file_get_contents("$data/state/parts.json"), $f['status']()['run'] ?? null]);
    $f['away']('hazel');
    $run();
    $f['settings']('', ['two' => 'off']);
    same('back: the share isn\'t backed up any more - nothing held for it', [['ok' => true, 'held' => 0, 'solved' => 1], []], [$look(), $held()]);
    $f['settings']();
    $run();
    $lk = fopen("$data/state/lock", 'c');
    flock($lk, LOCK_EX);
    $busy = $look();
    flock($lk, LOCK_UN);
    fclose($lk);
    same('back: never while a run holds the lock', [['ok' => false, 'why' => 'busy'], 1], [$busy, count($held())]);
    $f['back']('hazel');
    $run();
    $f['away']('hazel');
    $f['lock']('maple/kids/secret');
    $ds = 'ds:' . crc32('maple/kids/secret');
    // a folder no snapshot can hold, found on that pool while it was there (common.sh unheld_scan): named as long as the pool is waited for
    file_put_contents("$data/state/unheld.json", json_encode(['v' => 1, 'time' => time(), 'items' => [['reason' => 'subvol', 'base' => 'hazel', 'share' => 'two', 'path' => 'Sub', 'vms' => [], 'id' => str_repeat('ab', 16)]]]));
    $unheld = fn () => array_map(fn ($i) => "{$i['base']}:{$i['share']}/{$i['path']}", json_decode((string)file_get_contents("$data/state/unheld.json"), true)['items']);
    $run();
    $sub = $unheld();
    same('accept: a pool and a dataset missing - two errors, two entries with the click', [['errors', 2, 1, ['not_held_subvol', 'part_gone hazel: two', 'part_locked maple/kids/secret: kids']], ['base:hazel', $ds], [true, true]],
        [$errs(), array_column($held(), 'key'), array_column($held(), 'accept')]);
    [$rc, $o, $e] = runEnv(['bash', OFFICE_DIR . '/backup/setup.sh', '--check'], $f['env'], 120);
    check('accept: the setup\'s check in the terminal says the same - what is missing, then the folder no snapshot holds', $rc === 0
        && preg_match('#ERROR: hazel is missing.*WARNING: Not in the backup, neither here nor offsite: two/Sub - #s', $o . $e) === 1, "rc $rc\n$o$e");
    foreach (['base:../x', 'ds:12a', 'base:', 'hazel', 'base:a/b'] as $bad) {
        same("accept: $bad - not a key", ['ok' => false, 'why' => 'key'], $acc($bad));
    }
    $lk = fopen("$data/state/lock", 'c');
    flock($lk, LOCK_EX);
    $busy = $acc('base:hazel');
    flock($lk, LOCK_UN);
    fclose($lk);
    same('accept: never while a run holds the lock', [['ok' => false, 'why' => 'busy'], true], [$busy, isset($notes()['shares']['two']['on']['hazel'])]);
    same('accept: the pool - forgotten, the other one still held on the page', [['ok' => true, 'key' => 'base:hazel', 'name' => 'hazel'], false, [$ds]],
        [$acc('base:hazel'), isset($notes()['shares']['two']['on']['hazel']), array_column($held(), 'key')]);
    same('accept: … a folder on it no snapshot could hold - named until then, and off the page with the click', [['hazel:two/Sub'], []], [$sub, $unheld()]);
    $k = $kopia('kids');
    [, $out] = $run();
    same('accept: the next run backs the share up without the pool, the dataset\'s share is still held', [['errors', 1, 0, ['part_locked maple/kids/secret: kids']], '3 3 1', $k],
        [$errs(), $kopia('two'), $kopia('kids')], $out);
    same('accept: the dataset - accepted', [['ok' => true, 'key' => $ds, 'name' => 'maple/kids/secret'], []], [$acc($ds), $held()]);
    $snaps = $f['snaps']('maple/kids/secret');
    for ($i = 0; $i < 3; $i++) {
        [, $out] = $run();
    }
    same('accept: … the runs go on without it and stay ok; its local snapshots stay all the same', [$ok, '1 1 1', $snaps], [$errs(), $kopia('kids'), $f['snaps']('maple/kids/secret')], $out);
    $f['unlock']('maple/kids/secret');
    $f['back']('hazel');
    [, $out] = $run();
    same('accept: both there again - whole again, noted again, no yes left over', [$ok, '3', '3', true, []],
        [$errs(), substr($kopia('two'), -1), substr($kopia('kids'), -1), isset($notes()['shares']['two']['on']['hazel']), $notes()['accepted'] ?? null], $out);
    $f['lock']('maple/kids/secret');
    $f['away']('hazel');
    [, $out] = $run();
    same('accept: missing again later - held again', ['errors', 2, 0, ['part_gone hazel: two', 'part_locked maple/kids/secret: kids']], $errs(), $out);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The setup while a part is missing: said in the plan; Apply keeps the share's entry, where it lies and its folders. Up to
 *  2.86 Apply confirmed what was left as the new state, and the next check was content */
function testPartsSetup(): void
{
    $f = setupEfFixture('parts');
    ['tmp' => $tmp, 'data' => $data, 'fake' => $fake, 'mnt' => $mnt, 'setup' => $setup, 'json' => $json, 'apply' => $apply, 'coded' => $coded] = $f;
    @mkdir("$mnt/maple/media/films", 0700, true);
    file_put_contents("$mnt/maple/media/films/a", 'a');
    @mkdir("$mnt/maple/appdata/web", 0700, true);
    file_put_contents("$mnt/maple/appdata/web/a", 'a');
    file_put_contents("$fake/inspect.json", json_encode([setupEfContainer('kopia', 'imagegenius/kopia', [["$mnt/user/appdata/kopia", '/config'], [$f['root'], '/uso', false]])]));
    $setup('--plan');
    [$rc, $out] = $apply(['kopia|enabled' => 'yes', 'share|media|mode' => 'kopia', 'share|appdata|mode' => 'kopia'] + ($json('setup-plan.json')['P'] ?? []));
    $sec = function (string $n) use ($data): string {
        return preg_match('/^\[share "' . $n . '"\]\n.*?(?=^\[|\z)/ms', (string) @file_get_contents("$data/settings.ini"), $m) ? rtrim($m[0]) : '';
    };
    $good = $sec('media');
    $app = $sec('appdata');
    check('parts setup: … the apps\' share with the folders it knows', str_contains($app, "mode = kopia\n") && str_contains($app, 'kopia_known = /web/'), $app);
    check('parts setup: set up - the share with its id and where it lies', $rc === 0 && str_contains($good, "mode = kopia\n") && str_contains($good, 'id = zfs:' . crc32('maple/media')) && str_contains($good, 'locations = maple'), $out . $good);
    // its dataset locked: only the empty folder is there
    $mounts = (string) file_get_contents("$fake/mounts");
    $zfs = (string) file_get_contents("$fake/zfs.txt");
    file_put_contents("$fake/mounts", str_replace(["maple/media $mnt/maple/media zfs rw 0 0\n", "maple/appdata $mnt/maple/appdata zfs rw 0 0\n"], '', $mounts));
    file_put_contents("$fake/zfs.txt", preg_replace('#^(maple/(?:media|appdata)\t.*)\t-$#m', "$1\tunavailable", $zfs));
    rename("$mnt/maple/media/films", "$tmp/films");
    rename("$mnt/maple/appdata", "$tmp/appdata");
    mkdir("$mnt/maple/appdata", 0700);
    [$rc, $out] = $setup('--plan');
    $plan = $json('setup-plan.json');
    $said = array_map(fn ($m) => [$m['level'] ?? null, $m['params']['part'] ?? null, $m['params']['sources'] ?? null], $coded($plan['messages'] ?? [], 'part_missing'));
    sort($said);
    same('parts setup: the plan names what is missing and what isn\'t backed up', [0, [['warn', 'maple/appdata', 'appdata'], ['warn', 'maple/media', 'media']], true],
        [$rc, $said, in_array('media', array_column($plan['shares'] ?? [], 'name'), true)], $out);
    // L10: what went to Kopia of a held share is nobody's leftover, also when the share isn't in Unraid's view any more
    $src = fn (string $n) => ['source' => ['host' => 'kopia', 'userName' => 'root', 'path' => "/uso/$n"], 'startTime' => '2026-12-01T03:00:00Z'];
    file_put_contents("$fake/sources.json", json_encode([$src('media'), $src('appdata'), $src('old')]));
    file_put_contents("$tmp/bin/docker", str_replace(['"policy list"|"snapshot list") echo \'[]\' ;;', "      sh|cat) exit 0 ;;"],      # the sources, and the live test's marker
        ['"snapshot list") cat "$FAKE/sources.json" ;; "policy list") echo \'[]\' ;;', '      cat) cat "$FAKE_ROOT${2#/uso}" 2>/dev/null; exit 0 ;; sh) exit 0 ;;'], (string) file_get_contents("$tmp/bin/docker")));
    $listed = function (string $o): array {
        preg_match_all('#(active|orphaned) +/uso/(\S+)#', $o, $m);
        $l = array_combine($m[2], $m[1]);
        ksort($l);
        return $l;
    };
    rename("$mnt/maple/media", "$tmp/media-mp");
    [, $out] = $setup('--plan');
    $l = array_column($json('setup-plan.json')['kopia']['sources'] ?? [], 'state', 'source');
    ksort($l);
    [, $out2] = $setup('--kopia --yes');
    same('parts setup: L10 the held shares\' sources are active, never «orphaned», in the plan and in the terminal', [['root@kopia:/uso/appdata' => 'active', 'root@kopia:/uso/media' => 'active', 'root@kopia:/uso/old' => 'orphan'],
        ['appdata' => 'active', 'media' => 'active', 'old' => 'orphaned']], [$l, $listed($out2)], $out . $out2);
    rename("$tmp/media-mp", "$mnt/maple/media");
    // L6: zfs doesn't name a dataset that is mounted: nothing is proposed, nothing written
    $z = (string) file_get_contents("$fake/zfs.txt");
    file_put_contents("$fake/zfs.txt", preg_replace('#^maple/UnraidSecretaryOffice\t[^\n]*\n#m', '', $z));
    $ini = (string) file_get_contents("$data/settings.ini");
    $said = [];
    foreach (['--plan', '--apply', '--check', '--kopia'] as $m) {
        [$rc, $out] = $m === '--apply' ? $apply($plan['P'] ?? []) : $setup($m === '--kopia' ? '--kopia --yes' : $m);
        $said[$m] = [$rc !== 0, str_contains($out, 'ZFS did not name all datasets of the pool maple'), $ini === (string) file_get_contents("$data/settings.ini")];
    }
    same('parts setup: L6 zfs doesn\'t name every dataset - the setup ends with the pool\'s name, settings.ini as it was', array_fill_keys(['--plan', '--apply', '--check', '--kopia'], [true, true, true]), $said, $out);
    file_put_contents("$fake/zfs.txt", $z);
    [$rc, $out] = $apply($plan['P'] ?? []);
    same('parts setup: Apply while it is missing - the entries are as they were, the known folders too', [0, $good, $app], [$rc, $sec('media'), $sec('appdata')], $out);
    // back: nothing to say; then really moved to another pool - Apply writes where it lies now
    file_put_contents("$fake/mounts", $mounts);
    file_put_contents("$fake/zfs.txt", $zfs);
    rename("$tmp/films", "$mnt/maple/media/films");
    rmdir("$mnt/maple/appdata");
    rename("$tmp/appdata", "$mnt/maple/appdata");
    $setup('--plan');
    same('parts setup: back - not a word', [], $coded($json('setup-plan.json')['messages'] ?? [], 'part_missing'));
    @mkdir("$mnt/birch", 0700);
    rename("$mnt/maple/media", "$mnt/birch/media");
    file_put_contents("$fake/mounts", str_replace("maple/media $mnt/maple/media zfs", "birch $mnt/birch zfs rw 0 0\nbirch/media $mnt/birch/media zfs", $mounts));
    file_put_contents("$fake/zfs.txt", preg_replace('#^maple/media\t[^\n]*\n#m', "birch\t$mnt/birch\ton\t4711\t1\t-\nbirch/media\t$mnt/birch/media\ton\t4712\t5000\t-\n", $zfs));
    $setup('--plan');
    $plan = $json('setup-plan.json');
    [$rc, $out] = $apply($plan['P'] ?? []);
    same('parts setup: really moved to another pool - no word of a missing part, Apply writes where it lies now', [0, [], true, true],
        [$rc, $coded($plan['messages'] ?? [], 'part_missing'), str_contains($sec('media'), 'locations = birch'), str_contains($sec('media'), 'id = zfs:4712')], $out . $sec('media'));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The office: the engine's file read in exactly its shape, the reason at the share, the app and the VM, the click, the words */
function testPartsOffice(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-parts-office-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    @mkdir("$tmp/state", 0700, true);
    $file = "$tmp/state/parts-held.json";
    $good = ['key' => 'base:hazel', 'kind' => 'base', 'why' => 'gone', 'name' => 'hazel', 'accept' => true, 'sources' => ['two', 'web'], 'rows' => ['share:two', 'app:web']];
    $write = fn (array $held, array $more = []) => file_put_contents($file, json_encode($more + ['v' => 1, 'time' => 1000, 'run' => '20261208-0300', 'held' => $held]));
    same('parts office: no file - nothing held', [], backupPartsHeld($file));
    $write([$good, ['key' => 'ds:12', 'why' => 'locked', 'name' => 'maple/x', 'accept' => 'yes', 'sources' => ['x', 5, "a\nb"], 'rows' => ['share:x']],
            ['key' => '../x'] + $good, ['why' => 'melted'] + $good, ['name' => ''] + $good, 'text']);
    same('parts office: only entries in the engine\'s shape, only names in the lists; the click only for a plain true',
        [['key' => 'base:hazel', 'why' => 'gone', 'name' => 'hazel', 'accept' => true, 'sources' => ['two', 'web'], 'rows' => ['share:two', 'app:web'], 'time' => 1000, 'over' => null],
         ['key' => 'ds:12', 'why' => 'locked', 'name' => 'maple/x', 'accept' => false, 'sources' => ['x'], 'rows' => ['share:x'], 'time' => 1000, 'over' => null]], backupPartsHeld($file));
    $write([$good], ['v' => 2]);
    same('parts office: another version\'s file - nothing held', [], backupPartsHeld($file));

    // the truth beside settings.ini: the same reason at the share's path and at an app with a source of its own
    $write([$good]);
    file_put_contents("$tmp/settings.ini", "[general]\nsnap_prefix = uso-backup-\n[kopia]\nenabled = yes\ncontainer = kopia\nidentity = root@kopia\n[share \"two\"]\nmode = kopia\n[share \"docs\"]\nmode = kopia\n");
    $truth = ['runs' => 1, 'kopia' => ['good' => ['two' => 900, 'docs' => 900], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null, 'away' => null],
              'no_snaps' => [], 'new' => [], 'partner' => [], 'parts' => ['share:two' => true], 'cleared' => null];
    $s = backupReadSettings("$tmp/settings.ini");
    $i = fn (string $p) => (fn ($x) => [$x['level'], $x['why']])(backupProtectionInfo($p, $s, [], $truth));
    same('parts office: the truth reads the rows; the share says part_missing beside its earlier copies, another one doesn\'t',
        [['share:two' => true, 'app:web' => true], ['offsite', ['part_missing']], ['offsite', []]], [backupTruth($tmp)['parts'], $i('/mnt/user/two/a'), $i('/mnt/user/docs/a')]);
    // since when: the engine's results file, per row; one unknown - nothing said
    $h = fn (array $rows) => [['key' => 'base:hazel', 'rows' => $rows]];
    $res = ['kopia' => ['two' => ['good' => 500], 'docs' => ['good' => 900], 'app:web' => ['good' => 700], 'never' => ['good' => 0]], 'local' => ['share:two' => ['good' => 800], 'share:loc' => ['good' => 300]]];
    $set = backupReadSettings("$tmp/settings.ini") + ['share|loc' => ['mode' => ['snapshot']]];
    $g = fn (array $rows, ?array $r) => backupPartsGood($h($rows), $r, $set)[0]['good'];
    same('parts office: the last good backup of what is held - Kopia\'s for what goes there, the snapshot\'s for the rest, oldest and newest; one not known: none',
        [[500, 500], [300, 700], null, null, null], [$g(['share:two'], $res), $g(['share:two', 'app:web', 'share:loc'], $res), $g(['share:two', 'share:never'], $res), $g([], $res), $g(['share:two'], null)]);

    // the tick: only while something is held; the mounts others and calm - the engine looks once; its answer - the state anew
    $did = [];
    $held = $h(['share:two']);
    $tick = function (array $o) use (&$did, $held): array {
        $did = [];
        $r = backupPartsTick(0, $o + ['held' => $held, 'file' => $held, 'busy' => fn () => false, 'hired' => fn () => true, 'launch' => function () use (&$did) { $did[] = 'launch'; }, 'scan' => function () use (&$did) { $did[] = 'scan'; }]);
        return [$r, $did];
    };
    $no = [null, []];
    same('parts tick: nothing held - nothing; held - a look once the mounts are calm, one per change; busy - later; the file another - the state anew',
        [$no, $no, ['launched', ['launch']], $no, $no, $no, ['launched', ['launch']], $no, ['scan', ['scan']]],
        [$tick(['held' => [], 'stamp' => 'a']), $tick(['stamp' => 'a']), $tick(['stamp' => 'a']), $tick(['stamp' => 'a']), $tick(['stamp' => 'b']), $tick(['stamp' => 'b', 'busy' => fn () => true]), $tick(['stamp' => 'b']),
         $tick(['stamp' => 'b', 'held' => [$held[0] + ['good' => [1, 2]]]]), $tick(['stamp' => 'b', 'file' => []])]);
    $mt = fn (string ...$m) => array_map(fn ($x) => ['mount' => $x, 'fs' => 'zfs'], $m);
    same('parts tick: what counts - the pools, disks and datasets below /mnt and settings.ini; no container, no mount of a run, no plugged-in stick', [true, true, false, false],
        [backupPartsStamp($mt('/mnt/maple', '/mnt/maple/docs'), 1) === backupPartsStamp($mt('/mnt/maple/docs', '/mnt/maple', '/var/lib/docker/x', '/mnt/addons/UnraidSecretaryOffice/snapshots/a', '/mnt/disks/stick', '/mnt/user'), 1),
         backupPartsStamp($mt('/mnt/disk1'), 1) === backupPartsStamp($mt('/mnt/disk1'), 1),
         backupPartsStamp($mt('/mnt/maple'), 1) === backupPartsStamp($mt('/mnt/maple', '/mnt/maple/docs'), 1), backupPartsStamp($mt('/mnt/maple'), 1) === backupPartsStamp($mt('/mnt/maple'), 2)]);
    $php = (string) file_get_contents(OFFICE_DIR . '/agent/desks/backup.php');
    check('parts office: the Team Lead\'s own finding leads to the page, not to the setup; the click on what is back answers as settled', str_contains($php, "finding('part_missing', 'required', !\$parts,")
        && (bool) preg_match("/'part_missing', 'required'.{0,400}'#\/backup'\)/s", $php) && str_contains($php, "return ['ok' => true, 'back' => true, 'state' => backupScan()];"));
    same('parts office: a held source is neither «skipped by the array stop» nor «asleep»', [['b'], ['c']],
        (fn ($k) => [backupKopiaSkipped($k, false), backupKopiaSkipped($k, true)])(['skipped' => ['a', 'b', 'c'], 'skipped_why' => ['a' => 'part_missing', 'c' => 'asleep']]));

    // the words ×5: every code the engine makes here, and the page's
    $engine = (string) file_get_contents(OFFICE_DIR . '/backup/lib/parts.sh');
    preg_match_all('/parts_add "[^"]+" (?:base|ds) (?:"\$why"|(\w+))/', $engine, $m);
    preg_match_all('/why=(\w+)|\becho (gone|unreadable)\b/', $engine, $m2);
    $m2[1] = array_merge($m2[1], $m2[2]);
    $whys = array_values(array_unique(array_filter(array_merge($m[1], $m2[1]))));
    sort($whys);
    same('parts words: the engine\'s reasons', ['covered', 'gone', 'locked', 'new', 'unmounted', 'unreadable'], $whys);
    $missing = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $d = langFile(OFFICE_WEB . "/desks/backup/lang/$l.json");
        $c = langFile(OFFICE_WEB . "/lang/$l.json");
        foreach ($whys as $w) {
            isset($d["drift_code.part_$w"]) && $missing[] = "$l drift_code.part_$w: it is no change since the setup";
            foreach (["warn_code.part_$w", "notify_item.part_$w"] as $k) {
                if (!isset($d[$k]) || (!str_starts_with($k, 'notify') && !(str_contains($d[$k], '{part}') && str_contains($d[$k], '{sources}')))) {
                    $missing[] = "$l $k";
                }
            }
        }
        foreach (['message.place_part_missing', 'message.zfs_silent', 'setup.msg.zfs_silent', 'parts.accept_title_new', 'parts.accept_text_new', 'setup.msg.part_missing', 'notify.data_part_missing', 'notify.data_part_missing.subject',
                  'errors.part_stale', 'parts.accept', 'parts.accept_title', 'parts.accept_text', 'parts.accept_text_ds', 'parts.accept_text_covered', 'parts.copy_covered', 'parts.accept_go', 'parts.accepted', 'parts.back',
                  'parts.last', 'parts.last_between', 'bubble.part_solved', 'bubble.last_parts', 'check.part_missing', 'check.part_missing_how', 'partner.why_short.part_missing'] as $k) {
            isset($d[$k]) || $missing[] = "$l $k";
        }
        // the one who took a disk out reads that the click is meant for him; nobody does for a disk that can't be read
        // (a dataset locked or not mounted can be a copy: the sentence beside its button)
        if (!str_contains($d['parts.copy'] ?? '', '«' . $d['parts.accept'] . '»')) {
            $missing[] = "$l parts.copy: the button's label";
        }
        if (!str_contains($d['warn_code.part_gone'], $d['parts.accept']) || !str_contains($d['warn_code.part_new'], $d['parts.accept']) || str_contains($d['warn_code.part_unreadable'], $d['parts.accept']) || !str_contains($d['warn_code.part_unreadable'], '⟦Main⟧')
            || !str_contains($d['parts.accept_text'], '{sources}') || !str_contains($d['parts.accept_text_ds'], '{sources}')) {
            $missing[] = "$l: the click's words";
        }
        foreach (['protect.why.part_missing', 'protect.why_text.part_missing'] as $k) {
            isset($c[$k]) || $missing[] = "$l $k";
        }
    }
    same('parts words: all there in five languages, part and sources in every sentence of the page', [], $missing);

    // the page: one callout per part with the click at the error, the same thing not once more among the run's warnings, the rows' reason
    $node = testsNode();
    if ($node === '') {
        check('parts page: node not here — not run', true);
    } else {
        file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');
const cut = (a) => { const i = src.indexOf(a); if (i < 0) throw new Error('not found: ' + a); const j = src.indexOf('\n}\n', i); return src.slice(i, j + 3); };
const line = (a) => { const i = src.indexOf(a); if (i < 0) throw new Error('not found: ' + a); return src.slice(i, src.indexOf('\n', i) + 1); };
const fmt = { date: (t) => 'd' + Math.floor(t / 100) };
const block = (a) => { const i = src.indexOf(a); if (i < 0) throw new Error('not found: ' + a); const j = a.includes('partLast') ? src.indexOf('\n};\n', i) + 4 : src.indexOf(';\n', i) + 2; return src.slice(i, j).replace('const ', 'var '); };
let state = { parts_held: [{ key: 'base:hazel', why: 'gone', name: 'hazel', accept: true, sources: ['two', 'web'], rows: ['share:two', 'app:web'] }] };
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
eval(line('const partsHeld =').replace('const ', 'var ') + block('const partText =') + block('const partLast =') + block('const partsMissed ='));
const out = [partText(partsHeld()[0])];
const run = { warning_items: [{ code: 'part_gone', params: { key: 'base:hazel', part: 'hazel' } }, { code: 'part_locked', params: { key: 'ds:1', part: 'maple/x' } }, { code: 'source_now_empty', params: { sources: 'y' } }, null] };
out.push([partsMissed(run, true), partsMissed(run, false)], [partLast({ good: [510, 520] }), partLast({ good: [110, 520] }), partLast({ good: null }), partLast({})]);
state = {}; out.push(partsHeld().length);
out.push([true, false].map((accept) => partText({ why: 'covered', accept, name: 'x', sources: ['y'] }).endsWith(' parts.copy_covered')));
out.push(['locked', 'unmounted', 'gone', 'new', 'unreadable', 'covered'].map((why) => [true, false].map((accept) => partText({ why, accept, name: 'x', sources: ['y'] }).endsWith(' parts.copy'))));
console.log(JSON.stringify(out));
JS);
        [$code, $o, $e] = run([$node, "$tmp/t.js", OFFICE_WEB . '/desks/backup/desk.js'], 20);
        $copy = json_decode(trim($o), true);
        same('parts page: «is it a copy …» only for a dataset locked or not mounted, and only where the button is (not for the backup place\'s own)',
            [[true, false], [true, false], [false, false], [false, false], [false, false], [false, false]], is_array($copy) ? array_pop($copy) : null, $o . $e);
        same('parts page (1.99.6): a dataset with another on top - «is the one on top meant…» where the button is', [true, false], is_array($copy) ? array_pop($copy) : null, $o . $e);
        $o = json_encode($copy);
        same('parts page: the sentence with part and sources; an older agent: none',
            ['warn_code.part_gone {"sources":"two, web","part":"hazel"}', [['hazel'], ['maple/x']],
             ['parts.last {"when":"d5"}', 'parts.last_between {"from":"d1","to":"d5"}', '', ''], 0], json_decode(trim($o), true), $o . $e);
    }
    // the reason at the share's row and the app's, at no other — the agent's since 1.99.8 (F2: backupProtectionTruth())
    $t = ['runs' => 1, 'cleared' => null, 'no_snaps' => [], 'partner' => [], 'parts' => ['share:two' => true, 'app:web' => true], 'unheld' => [],
          'kopia' => ['held' => false, 'good' => ['two' => 9, 'docs' => 9], 'last' => [], 'gone' => false, 'stuck' => null, 'away' => null]];
    same('parts page: the reason at the share\'s, the app\'s row, at no other',
        [true, false, true, false], array_map(fn ($c) => in_array('part_missing', backupProtectionTruth('offsite', ['share' => $c[0], 'rel' => '', 'source' => $c[0]], [], $t, $c[1] ?? null)['why'], true),
            [['two'], ['docs'], ['docs', 'app:web'], ['docs', 'app:other']]));
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    check('parts page: the click asks first (Cancel focused) and posts the key; said once', str_contains($js, "Office.api.post(`\${ID}.part_accept`, { key })")
        && str_contains($js, "ok = button(T('parts.accept'), 'small plain', () => partAccept(h.key));") && str_contains($js, "w.code.startsWith('part_') && w.params && w.params.key) return '';")
        && str_contains($js, "T(h.why === 'covered' ? 'parts.accept_text_covered' : key.startsWith('ds:') ? 'parts.accept_text_ds' : h.why === 'new' ? 'parts.accept_text_new' : 'parts.accept_text'") && str_contains($js, "T(j.back ? 'parts.back' : 'parts.accepted'")
        && str_contains($js, "out.push(T('bubble.part_solved', { parts: partsMissed(last, false).join(', ') }));"));
    try {
        $r = backupPartAccept('base:../x');
    } catch (Problem $p) {
        $r = $p->key ?? $p->getMessage();
    }
    check('parts office: a key the engine doesn\'t hold is never passed on', is_string($r) && $r !== '', json_encode($r));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * A missing part (engine 2.87) and a folder no snapshot can hold (2.86.3) at once: what each is called on the page, the Team
 * Lead's finding beside his others, the page's callout and bubble - each said once
 */
function testPartsUnheld(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-parts-unheld-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    @mkdir("$tmp/state", 0700, true);
    file_put_contents("$tmp/settings.ini", "[general]\nsnap_prefix = uso-backup-\n[kopia]\nenabled = yes\ncontainer = kopia\nidentity = root@kopia\n[share \"two\"]\nmode = kopia\n[share \"docs\"]\nmode = kopia\n");
    $s = backupReadSettings("$tmp/settings.ini");
    $un = fn (string $share, string $path, array $vms = [], string $key = '', bool $ok = false) => ['reason' => 'subvol', 'share' => $share, 'path' => $path, 'vms' => $vms, 'key' => $key, 'accepted' => $ok, 'later' => []];
    $truth = ['runs' => 1, 'kopia' => ['good' => ['two' => 900, 'docs' => 900], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null, 'away' => null],
              'no_snaps' => [], 'new' => [], 'partner' => [], 'parts' => ['share:two' => true], 'cleared' => null, 'unheld' => [$un('two', 'vm/Debian', ['Debian']), $un('docs', 'x')]];
    $i = fn (string $p) => (fn ($x) => [$x['level'], $x['why']])(backupProtectionInfo($p, $s, [], $truth));
    same('parts unheld: a held share with such a folder says both; the folder itself is in no backup, also while its share is held; beside it only the missing part',
        [['offsite', ['part_missing', 'held_partly']], ['none', ['not_held']], ['offsite', ['part_missing']], ['offsite', ['held_partly']]],
        [$i('/mnt/user/two'), $i('/mnt/user/two/vm/Debian/disk.img'), $i('/mnt/user/two/photos'), $i('/mnt/user/docs')]);
    same('parts unheld: in one line as the engine names them - the VMs\' first, at most five',
        ['VM Debian, VM Two (two/vm/Debian), docs/x', '', 'docs/1, docs/2, docs/3, docs/4, docs/5 + 2'],
        [backupUnheldNames([$un('docs', 'x'), $un('two', 'vm/Debian', ['Debian', 'Two'])]), backupUnheldNames([]), backupUnheldNames(array_map(fn ($n) => $un('docs', (string) $n), range(1, 7)))]);
    $php = (string) file_get_contents(OFFICE_DIR . '/agent/desks/backup.php');
    check('parts unheld: the Team Lead has a finding of its own for each, both lead to the page, not to the setup',
        str_contains($php, "\$unheld = array_values(array_filter(backupTruth()['unheld'], fn (\$u) => !\$u['accepted']));")
        && (bool) preg_match("/finding\('not_held', 'recommended', !\\\$unheld,.{0,120}'#\/backup'\)/s", $php) && str_contains($php, "finding('part_missing', 'required', !\$parts,"));
    // «that's intended» of such a folder: the key and the yes only in the engine's shape; the levels stay as they are
    $k = 'sub:fast:0a1b2c3d-0000-1111-2222-333344445555';
    file_put_contents("$tmp/state/unheld.json", json_encode(['v' => 1, 'time' => 1, 'items' => array_map(fn ($x) => $x + ['reason' => 'subvol', 'share' => 'docs', 'path' => 'x', 'vms' => []],
        [['key' => $k, 'accepted' => true], ['key' => $k, 'accepted' => 'yes'], ['key' => 'sub:../x:' . md5('x'), 'accepted' => true], ['key' => "$k\n", 'accepted' => true], ['accepted' => true], []])]));
    same('parts unheld: accepted only with a key in its shape and a plain true', [[$k, true], [$k, false], ['', false], ['', false], ['', false], ['', false]],
        array_map(fn ($u) => [$u['key'], $u['accepted']], backupTruth($tmp)['unheld']));
    file_put_contents("$tmp/state/unheld.json", json_encode(['v' => 1, 'time' => 2, 'items' => [['reason' => 'subvol', 'share' => 'docs', 'path' => 'x', 'vms' => [], 'key' => $k, 'accepted' => false, 'later' => ['vm:Debian 2', 'app:web', 'x', 5, "vm:a\nb"]]]]));
    same('parts unheld: who uses it since the click — only names in their shape', [['vm:Debian 2', 'app:web']], array_column(backupTruth($tmp)['unheld'], 'later'));
    $levels = fn (bool $ok) => array_map(fn ($p) => (fn ($x) => [$x['level'], $x['why']])(backupProtectionInfo($p, $s, [], ['parts' => [], 'unheld' => [$un('docs', 'x', [], $k, $ok)]] + $truth)), ['/mnt/user/docs', '/mnt/user/docs/x/a']);
    same('parts unheld: said to be intended — it is «not in the backup» all the same', [[['offsite', ['held_partly']], ['none', ['not_held']]], $levels(false)], [$levels(true), $levels(true)]);
    $bad = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $d = langFile(OFFICE_WEB . "/desks/backup/lang/$l.json");
        isset($d['check.not_held'], $d['check.not_held_how'], $d['unheld.text'], $d['unheld.text_more'], $d['unheld.title_more'], $d['unheld.go'], $d['unheld.undo'], $d['pd.unheld_ok'], $d['unheld.later']) && str_contains($d['unheld.later'], '{names}')
            && str_contains($d['check.not_held_how'], '{names}') && str_contains($d['unheld.title'], '{name}') && str_contains($d['unheld.accepted'], '{names}') && str_contains($d['unheld.undone'], '{names}')
            && str_contains($d['help.subvol_text'], $d['parts.accept']) && str_contains($d['help.subvol_text'], $d['unheld.undo']) || $bad[] = $l;
    }
    same('parts unheld: the finding\'s and the click\'s words ×5, the help names both buttons as they are', [], $bad);
    // only what the page showed goes to the engine
    $list = [$un('docs', 'x', [], $k), $un('docs', 'y', [], 'sub:fast:' . md5('y'), true), $un('docs', 'z')];
    $pick = function (array $keys, bool $accept) use ($list): string {
        try {
            return backupUnheldNames(backupUnheldPick($list, $keys, $accept));
        } catch (Problem $p) {
            return $p->key;
        }
    };
    same('parts unheld: the open one to accept, the accepted one to take back; the other way round, another key, one among others, none, one without a key — nothing is passed on',
        ['docs/x', 'docs/y', ...array_fill(0, 7, 'part_stale')],
        [$pick([$k], true), $pick(['sub:fast:' . md5('y')], false), $pick([$k], false), $pick(['sub:fast:' . md5('y')], true), $pick(["$k;x"], true), $pick([$k, 'base:hazel'], true), $pick([], true), $pick([''], true),
         $pick([$k, ...array_map(fn ($i) => 'sub:fast:' . md5((string) $i), range(1, 500))], true)]);
    $node = testsNode();
    if ($node === '') {
        check('parts unheld: node not here — not run', true);
        exec('rm -rf ' . escapeshellarg($tmp));
        return;
    }
    file_put_contents("$tmp/u.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const strings = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const el = (tag, cls, text) => ({ tag, cls: cls || '', text: text == null ? '' : String(text), kids: [], dataset: {}, style: {}, classList: { add() {}, toggle() {} },
  appendChild(c) { this.kids.push(c); return c; }, append(...c) { this.kids.push(...c); }, replaceChildren(...c) { this.kids = c; }, setAttribute() {}, addEventListener() {} });
const all = {}; Object.entries(strings).forEach(([k, v]) => { all['backup.' + k] = v; });
globalThis.Office = { scope: () => T, t: T, el, strings: all, fmt: { relative: () => 'W', date: (t) => 'D' + t, time: () => 'T' }, desk: () => {}, desks: new Map(), places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {},
  has: (k) => k in all, store: () => null, storeJson: () => null, agent: { running: true }, place: (k, n) => n, keepInPlace: () => {} };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const now = Math.floor(Date.now() / 1000);
const part = { key: 'base:hazel', why: 'gone', name: 'hazel', accept: true, sources: ['two'], rows: ['share:two'] };
const u = (share, path, vms) => ({ reason: 'subvol', share, path, vms: vms || [] });
const base = (o) => ({ found: true, compatible: true, settings_found: true, running: false, drift: { items: [] }, shares: [], settings: {}, schedule: {}, ...o });
const run = (codes) => ({ run: 'r', started: now - 9, finished: now - 5, result: codes.some((c) => c.startsWith('part_')) ? 'errors' : 'warnings', errors: codes.filter((c) => c.startsWith('part_')).length, warnings: 1,
  warning_items: codes.map((c) => ({ code: c, params: c.startsWith('part_') ? { key: 'base:hazel', part: 'hazel', sources: 'two' } : { list: 'two/a' } })) });
const look = (s) => { b.setState(base(s)); return [b.notices().map((n) => n.text), b.bubbleText().filter((x) => !/last_|no_schedule/.test(x))]; };
const out = {};
out.names = b.unheldNames([u('docs', 'x'), u('two', 'v', ['Debian', 'Two'])]) + ' | ' + b.unheldNames([1, 2, 3, 4, 5, 6, 7].map((n) => u('docs', n)));
out.both = look({ parts_held: [part], truth: { runs: 1, unheld: [u('two', 'a')] }, history: [run(['part_gone', 'not_held_subvol'])] });
out.one = look({ parts_held: [], truth: { runs: 1, unheld: [u('two', 'a')] }, history: [run(['not_held_subvol'])] });
out.solved = look({ parts_held: [], truth: { runs: 1, unheld: [] }, history: [run(['not_held_subvol'])] });
out.old = look({ parts_held: [], truth: { runs: 1 }, history: [run(['not_held_subvol'])] });
out.other = look({ parts_held: [], truth: { runs: 1, unheld: [] }, history: [{ ...run([]), warnings: 1 }] });
// «That's intended…»: the button at the callout, what it asks and sends, the share's details
(async () => {
const key = (n) => 'sub:fast:' + String(n).repeat(32);
const k = (path, n, accepted, vms) => ({ ...u('two', path, vms), key: n ? key(n) : '', accepted: !!accepted });
const posts = [], toasts = [];
let dlg = null;
Object.assign(Office, { freshState: async () => true, toast: (x) => toasts.push(x), go: () => {}, errorText: (e) => 'E ' + e.key, api: { post: async (a, p) => { posts.push([a, p]); return { ok: true }; } },
  dialog: (o) => { dlg = o; o.ui = { buttons: o.buttons.map(() => ({ disabled: false, focused: false, focus() { this.focused = true; } })) }; return o.ui; } });
const btn = (n) => n.kids.filter((x) => x && x.tag === 'button').map((x) => x.text);
const callout = (list) => { b.setState(base({ parts_held: [], truth: { runs: 1, unheld: list }, history: [] })); return b.notices().map((n) => [n.text, btn(n)]); };
out.later = callout([{ ...k('a', 1), later: ['vm:Debian', 'app:web'] }, { ...k('c', 3), later: ['app:web'] }, { ...k('b', 2, true), later: [] }])[0][0];
out.click = [callout([k('a', 1), k('b', 2, true)]), callout([k('b', 2, true)]), callout([k('a', 0)])];
const ask = () => [dlg.title, dlg.body.kids.map((x) => x.text || x.kids.map((l) => [l.kids[1].text, l.kids[0].checked])), dlg.buttons.map((x) => x.text), dlg.ui.buttons.map((x) => x.disabled), dlg.ui.buttons[0].focused];
const quiet = async (f) => { try { await f(); } catch (e) { if (!/render|document|root|null|undefined/.test(String(e))) throw e; } };     // the page isn't drawn here
callout([k('a', 1, false, ['Debian']), k('b', 2, true)]);
await b.unheldAccept([key(1), key(2)]);
out.ask1 = ask(); await quiet(() => dlg.buttons[1].act());
callout([k('a', 1), k('c', 3), k('d', 0)]);
await b.unheldAccept([key(1), key(3), '']);
out.ask2 = ask(); out.none = await dlg.buttons[1].act();
const tick = dlg.body.kids[1].kids[1].kids[0]; tick.checked = true; tick.onchange();
out.ticked = dlg.ui.buttons[1].disabled; await quiet(() => dlg.buttons[1].act());
callout([k('b', 2, true)]); dlg = null;
await quiet(() => b.unheldUndo(key(2)));
out.undo = dlg; out.posts = posts; out.toasts = toasts;
callout([k('a', 1), k('b', 2, true), { ...u('docs', 'z'), key: key(4), accepted: true }]);
const det = b.protectionDetail({ name: 'two', mode: 'snapshot', method: 'auto', fs: [], excluded: [], ignores: [] }, true).kids[0].kids;
out.detail = det.map((x, i) => (x.tag === 'dt' && x.text === 'pd.unheld' ? det[i + 1].kids.filter((y) => y && y.tag).map((y) => y.text || y.kids.filter((z) => z.tag).map((z) => z.text).join()) : null)).filter(Boolean);
console.log(JSON.stringify(out));
})().catch((e) => { console.log(String(e && e.stack)); });
JS);
    [, $o, $e] = run([$node, "$tmp/u.js", OFFICE_WEB . '/desks/backup/desk.js', OFFICE_WEB . '/desks/backup/lang/en.json'], 20);
    $r = json_decode(trim($o), true) ?? [];
    $gone = 'warn_code.part_gone {"sources":"two","part":"hazel"}';
    $sub = 'warn_code.not_held_subvol {"list":"two/a"}';
    same('parts unheld page: the names as the engine has them', 'VM Debian, VM Two (two/v), docs/x | docs/1, docs/2, docs/3, docs/4, docs/5 + 2', $r['names'] ?? null, $o . $e);
    same('parts unheld page: both at once - a callout each, not once more in the bubble', [[$gone, $sub], []], $r['both'] ?? null, $o . $e);
    same('parts unheld page: only the folder - its callout, no «its log says which»', [[$sub], []], $r['one'] ?? null);
    same('parts unheld page: solved since the run - said so; an older agent - the run\'s warning as before; a warning without a code - its log says it',
        [[[], ['bubble.part_solved {"parts":"two/a"}']], [[], [$sub]], [[], ['bubble.warn_in_log']]], [$r['solved'] ?? null, $r['old'] ?? null, $r['other'] ?? null]);
    $c = fn (string $l) => "warn_code.not_held_subvol {\"list\":\"$l\"}";
    same('parts unheld page: the click at the callout, which names only what nobody said is intended; nothing left - no callout; no uuid - no click',
        [[[$c('two/a'), ['parts.accept']]], [], [[$c('two/a'), []]]], $r['click'] ?? null, $o . $e);
    same('parts unheld page: one that came after the click - the callout says who, each once', $c('two/a, two/c') . ' unheld.later {"names":"VM Debian, web"}', $r['later'] ?? null, $o . $e);
    same('parts unheld page: one folder - the dialog names it and says what the click means, «Cancel» focused; several - each with a tick, none ticked, nothing sent without one',
        [['unheld.title {"name":"VM Debian (two/a)"}', ['unheld.text'], ['common.cancel', 'unheld.go'], [false, false], true],
         ['unheld.title_more', ['unheld.text_more', [['two/a', false], ['two/c', false]]], ['common.cancel', 'unheld.go'], [false, true], true], false, false],
        [$r['ask1'] ?? null, $r['ask2'] ?? null, $r['none'] ?? null, $r['ticked'] ?? null], $o . $e);
    $key = fn (int $n) => 'sub:fast:' . str_repeat((string) $n, 32);
    same('parts unheld page: exactly the chosen ones are sent; taken back at once, without a question',
        [[['backup.unheld_accept', ['keys' => [$key(1)]]], ['backup.unheld_accept', ['keys' => [$key(3)]]], ['backup.unheld_undo', ['keys' => [$key(2)]]]],
         ['unheld.accepted {"names":"VM Debian (two/a)"}', 'unheld.accepted {"names":"two/c"}', 'unheld.undone {"names":"two/b"}'], null], [$r['posts'] ?? null, $r['toasts'] ?? null, $r['undo'] ?? null], $o . $e);
    same('parts unheld page: the share\'s details say both «not in the backup» - with the click, or why there is no warning and the way back',
        [['a', 'pd.unheld_hint', 'parts.accept'], ['b', 'pd.unheld_ok', 'unheld.undo']], $r['detail'] ?? null, $o . $e);
    // the rows' reasons are the agent's since 1.99.8 (F2: backupProtectionTruth(), the one place)
    $t = ['runs' => 1, 'cleared' => null, 'no_snaps' => [], 'partner' => [], 'parts' => ['app:web' => true], 'unheld' => [['share' => 'two', 'path' => 'web/cache']],
          'kopia' => ['held' => false, 'good' => ['two' => 9], 'last' => [], 'gone' => false, 'stuck' => null, 'away' => null]];
    $row = backupProtectionTruth('offsite', ['share' => 'two', 'rel' => 'web', 'source' => 'two'], [], $t, 'app:web');
    same('parts unheld page: an app that is both - held and «not all of it», its level stays (the agent\'s row)', ['offsite', ['part_missing', 'held_partly']], [$row['level'], $row['why']]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The net: a source that went up empty while its state before had files is a warning, once - and only that */
function testPartsNet(): void
{
    if (posix_getuid() !== 0) {
        check('parts net: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('net');
    ['run' => $run, 'errs' => $errs, 'fake' => $fake, 'clock' => $clock, 'kopia' => $kopia] = $f;
    // the states before are this server's runs (2.87.4: history.jsonl names them, with this server's identity - the fixture's
    // var.ini names no GUID: «-»); $whose: run id => identity (null: none noted, an engine before 2.87.3), also another's
    $hl = "{$f['data']}/state/history.jsonl";
    $whose = function (array $runs) use ($hl): void {
        foreach ($runs as $r => $ids) {
            file_put_contents($hl, json_encode(['run' => $r, 'result' => 'ok', 'packages' => $ids === null ? ['base' => '/x'] : ['base' => '/x', 'server' => $ids]]) . "\n", FILE_APPEND);
        }
    };
    $ours = fn (array $runs) => $whose(array_fill_keys($runs, ['-']));
    // Kopia's list after the upload: [source, files before, files now, (files of the first state), (bytes before, bytes now)] - «now»
    // carries the id of the run that is about to start
    $list = function (array $sources) use ($fake, $clock, $ours): void {
        $ours(['20251231-0300', '20260101-0300']);
        $ts = date('Ymd-Hi', intdiv(testsClockNow($clock), 60) * 60 + 60);
        $l = [];
        foreach ($sources as $x) {
            [$path, $was, $is] = $x;
            $first = $x[3] ?? null;
            $b = $x[4] ?? null;
            foreach (['2025-12-31T03:00:00Z' => [$first ?? $was, 'run 20251231-0300', $b[0] ?? null], '2026-01-01T03:00:00Z' => [$was, 'run 20260101-0300', $b[0] ?? null],
                      '2026-01-02T03:00:00Z' => [$is, "run $ts", $b[1] ?? null]] as $t => [$n, $d, $size]) {
                $l[] = ['source' => ['host' => 'kopia', 'userName' => 'root', 'path' => $path], 'description' => $d, 'startTime' => $t,
                        'rootEntry' => ['summ' => ['files' => $n] + ($size === null ? [] : ['size' => $size])]];
            }
        }
        file_put_contents("$fake/kopia.json", json_encode($l));
    };
    $run();
    $list([['/uso/docs', 5, 0], ['/uso/.apps/pg', 3, 0], ['/uso/two', 5, 3], ['/uso/domains', 0, 0]]);
    [$code, $out] = $run();
    $it = array_values(array_filter($f['status']()['warning_items'] ?? [], fn ($w) => $w['code'] === 'source_now_empty'));
    same('net: empty now, files before - one warning naming both; a few files fewer (5 to 3), or empty before too: nothing', [0, ['warnings', 0, 1, ['source_now_empty']], [['code' => 'source_now_empty', 'params' => ['sources' => 'pg, docs']]], []],
        [$code, $errs(), $it, $f['held']()], $out);
    // 2.87.3 (audit 1990, engine-parts F7): the net is relative - less than half the files, or the bytes, of the state before is said
    // with both numbers, per source; never a hold. Not for a small source (before: under 20 files and under 100 MiB); said once - again
    // only after the source was back at what it had before the drop last said. $hist: source => its states [files, bytes], the last this run's
    $hist = function (array $sources, bool $mine = true) use ($fake, $clock, $ours): void {
        $ts = date('Ymd-Hi', intdiv(testsClockNow($clock), 60) * 60 + 60);
        $l = [];
        if ($mine) {
            $ours(array_map(fn ($i) => sprintf('202601%02d-0300', $i), range(1, 9)));
        }
        foreach ($sources as $path => $states) {
            foreach (array_values($states) as $i => [$n, $size]) {
                $l[] = ['source' => ['host' => 'kopia', 'userName' => 'root', 'path' => $path], 'description' => $i === count($states) - 1 ? "run $ts" : sprintf('run 202601%02d-0300', $i + 1),
                        'startTime' => sprintf('2026-01-%02dT03:00:00Z', $i + 1), 'rootEntry' => ['summ' => ['files' => $n, 'size' => $size]]];
            }
        }
        file_put_contents("$fake/kopia.json", json_encode($l));
    };
    $shrank = function () use ($f): array {
        $it = array_values(array_filter($f['status']()['warning_items'] ?? [], fn ($w) => $w['code'] === 'source_shrank'));
        usort($it, fn ($x, $y) => strcmp($x['params']['source'], $y['params']['source']));
        return array_map(fn ($w) => [$w['params']['source'], $w['params']['files_was'], $w['params']['files'], $w['params']['size_was'], $w['params']['size']], $it);
    };
    $mib = 1048576;
    $hist(['/uso/two' => [[40, 0], [40, 0], [15, 0]], '/uso/docs' => [[3, 400 * $mib], [3, 400 * $mib], [3, 190 * $mib]], '/uso/kids' => [[40, 0], [40, 0], [20, 0]],
           '/uso/plain' => [[19, 90 * $mib], [19, 90 * $mib], [2, $mib]]]);
    [$code, $out] = $run();
    same('net (2.87.3, was «nothing» for 5 to 1): less than half the files (two: 40 to 15) or the bytes (docs) - a warning each, naming the source and both numbers; half or more (kids 40 to 20) or a small source (plain: 19 files, 90 MiB): nothing; nothing held',
        [0, 'warnings', [['docs', '3', '3', '400MB', '190MB'], ['two', '40', '15', '0B', '0B']], [], true],
        [$code, $errs()[0], $shrank(), $f['held'](), str_contains($out, 'Far fewer files or bytes in this backup than in the one before: two - files 40 -> 15')], $out);
    // said once: an inbox emptied every night
    $hist(['/uso/two' => [[100, 0], [30, 0], [90, 0], [20, 0]], '/uso/docs' => [[100, 0], [30, 0], [10, 0]], '/uso/kids' => [[100, 0], [30, 0], [100, 0], [20, 0]]]);
    [, $out] = $run();
    same('net: said once - a second drop without the source back at what it had before the first (two: 100, 30, 90, 20; docs: 100, 30, 10) is not said again; back at 100 first (kids) it is',
        [['kids', '100', '20', '0B', '0B']], $shrank(), $out);
    $list([['/uso/docs', 0, 0], ['/uso/two', 5, 5]]);
    [, $out] = $run();
    same('net: said once - the next run the state before is empty too', ['ok', 0, 0, []], $errs(), $out);
    $list([['/uso/docs', 5, 0, 0]]);
    [, $out] = $run();
    same('net: an inbox, full and empty by turns (an earlier state was empty) - nothing', ['ok', 0, 0, []], $errs(), $out);
    // the state is of another run (this one didn't upload it): not its business
    $list([['/uso/docs', 5, 0]]);
    testsClockRun($clock);
    [, $out] = $run();
    same('net: an empty state of another run - not said by this one', ['ok', 0, 0, []], $errs(), $out);

    // 2.87.4 (the move page; the tester of 1.99.8 on a new server: «uso-dead-db — files 219 → 3» without a word why): the state
    // before was made by no run of this server's - the old server's sources go on under the same names - and the drop says so
    $other = function () use ($f): array {
        $it = array_values(array_filter($f['status']()['warning_items'] ?? [], fn ($w) => in_array($w['code'], ['source_shrank_other', 'source_empty_other'], true)));
        return array_map(fn ($w) => [$w['code'], $w['params']['source'] ?? $w['params']['sources'], $w['params']['files_was'] ?? null, $w['params']['files'] ?? null], $it);
    };
    $big = [[219, 162 * $mib], [3, 54 * 1024]];
    file_put_contents($hl, '');
    $hist(['/uso/.apps/uso-dead-db' => $big, '/uso/docs' => [[40, 0], [0, 0]]], false);
    [, $out] = $run();
    same('net (2.87.4): the state before no run of this server\'s made (history.jsonl doesn\'t name it, no run here is older) - its own words: the drop and the empty one; never «source_shrank»',
        [[['source_shrank_other', 'uso-dead-db', '219', '3'], ['source_empty_other', 'docs', null, null]], [], 'warnings', true],
        [$other(), $shrank(), $errs()[0], str_contains($out, 'The one before is not one of this server\'s backups')], $out);
    // the data folder came back from the old server first (its history.jsonl): the run named there, with the old server's identity,
    // and none of the pools and disks its notes name is here
    $notes = "{$f['data']}/state/parts.json";
    $storage = function (bool $here) use ($notes): void {
        $j = readJson($notes) ?? [];
        foreach ($j['shares'] ?? [] as $sh => $v) {
            foreach ($v['on'] ?? [] as $b => $on) {
                $j['shares'][$sh]['on'][$b]['id'] = $here ? $on['id'] : 'old-' . $b;
            }
        }
        file_put_contents($notes, json_encode($j));
    };
    $storage(false);
    $hist(['/uso/.apps/uso-dead-db' => [[219, 162 * $mib], [219, 162 * $mib], [3, 54 * 1024]]], false);
    $whose(['20260101-0300' => ['0123456789abcdef'], '20260102-0300' => ['0123456789abcdef']]);
    [, $out] = $run();
    same('net (2.87.4): … the state before is a run of the old server\'s in the history that came back - its own words',
        [['source_shrank_other', 'uso-dead-db', '219', '3']], $other(), $out);
    // a new stick (review 3, F4): both GUIDs changed, so every earlier run carries another identity - the pools and disks are the
    // same, so is the server: a real shrink keeps its words; also when the state before is of a run that died before its line
    foreach (['named' => '20260102-0300', 'not named, a run before it is' => '20251201-0300'] as $why => $id) {
        file_put_contents($hl, '');
        $hist(['/uso/.apps/uso-dead-db' => [[219, 162 * $mib], [219, 162 * $mib], [3, 54 * 1024]]], false);
        $whose([$id => ['0123456789abcdef']]);
        $storage(true);
        [, $out] = $run();
        same("net (2.87.4): a new stick - the state before of another identity ($why), the same pools and disks: «source_shrank» as before", [[], [['uso-dead-db', '219', '3', '162MB', '54KB']]], [$other(), $shrank()], $out);
    }
    // another identity and no note which pools and disks there were: not known, as before
    file_put_contents($hl, '');
    $hist(['/uso/.apps/uso-dead-db' => [[219, 162 * $mib], [219, 162 * $mib], [3, 54 * 1024]]], false);
    $whose(['20260102-0300' => ['0123456789abcdef']]);
    unlink($notes);
    [, $out] = $run();
    same('net (2.87.4): … another identity, no notes - not known, «source_shrank» as before', [[], [['uso-dead-db', '219', '3', '162MB', '54KB']]], [$other(), $shrank()], $out);
    // this server's own: a real shrink warns as before - its run named with this server's identity, or none (an engine before
    // 2.87.3), or not named but a run of this server's is older (one died before its line)
    foreach (['its identity' => fn () => $whose(['20260102-0300' => ['-']]), 'none noted' => fn () => $whose(['20260102-0300' => null]),
              'an older run here' => fn () => $whose(['20251201-0300' => ['-']])] as $why => $mark) {
        file_put_contents($hl, '');
        $hist(['/uso/.apps/uso-dead-db' => [[219, 162 * $mib], [219, 162 * $mib], [3, 54 * 1024]]], false);
        $mark();
        [, $out] = $run();
        same("net (2.87.4): the state before this server's ($why) - «source_shrank» as before", [[], [['uso-dead-db', '219', '3', '162MB', '54KB']]], [$other(), $shrank()], $out);
    }
    // not known: the history full and beginning after the state before - as before
    file_put_contents($hl, implode('', array_map(fn ($i) => json_encode(['run' => sprintf('20260301-%04d', $i), 'result' => 'ok', 'packages' => ['server' => ['-']]]) . "\n", range(1, 200))));
    $hist(['/uso/.apps/uso-dead-db' => [[219, 162 * $mib], [219, 162 * $mib], [3, 54 * 1024]]], false);
    [, $out] = $run();
    same('net (2.87.4): a full history that begins after the state before - not known, «source_shrank» as before', [[], [['uso-dead-db', '219', '3', '162MB', '54KB']]], [$other(), $shrank()], $out);
    // … full with the runs that were skipped (review 3, F4: they push runs out too): five of the 200, and all of them
    foreach ([5, 200] as $n) {
        file_put_contents($hl, implode('', array_map(fn ($i) => json_encode($i > 200 - $n ? ['run' => sprintf('20260301-%04d', $i), 'result' => 'skipped']
            : ['run' => sprintf('20260301-%04d', $i), 'result' => 'ok', 'packages' => ['server' => ['-']]]) . "\n", range(1, 200))));
        $hist(['/uso/.apps/uso-dead-db' => [[219, 162 * $mib], [219, 162 * $mib], [3, 54 * 1024]]], false);
        [, $out] = $run();
        same("net (2.87.4): … a full history, $n of its lines skipped runs - the same", [[], [['uso-dead-db', '219', '3', '162MB', '54KB']]], [$other(), $shrank()], $out);
    }
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** How full states could still be lost (the review of 2026-12-08): what is noted and not provably empty or gone on purpose is missing */
function testPartsLoss(): void
{
    if (posix_getuid() !== 0) {
        check('parts loss: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('loss', ['retention' => '2 0 0']);
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'data' => $data, 'tmp' => $tmp, 'fake' => $fake, 'st' => $st, 'notes' => $notes, 'kopia' => $kopia, 'put' => $put] = $f;
    $ok = ['ok', 0, 0, []];
    $held = ['errors', 1, 0, ['part_gone hazel: two']];
    $hook = fn (string $sh) => file_put_contents("$fake/hook", $sh . "\nrm -f \"\$FAKE/hook\"\n");
    $same = fn (string $s) => array_unique(explode(' ', $kopia($s)));

    // L2: asleep on every night since the update
    $f['settings'](); $run(); $run();
    file_put_contents("$data/settings.ini", str_replace("min_free_gb = 0\n", "min_free_gb = 0\nasleep_pools = skip\n", (string) file_get_contents("$data/settings.ini")));
    unlink("$data/state/parts.json");
    $st->sleep['hazel'] = 1;
    $run(); $run();
    $n = $notes()['shares']['two']['on']['hazel']['n'] ?? null;
    unset($st->sleep['hazel']);
    $f['away']('hazel');
    $run(); [, $out] = $run();
    same('loss L2: a pool that slept on every night since the update, then gone - known (not looked at), held', [-1, $held, ['3']], [$n, $errs(), $same('two')], $out);
    $f['back']('hazel');
    $f['settings']();
    $run();

    // L3: it drops out during the run; a disk that gives errors then; one too slow to say
    $hook('mv "$MNT/hazel" "$FAKE_TMP/aside/hazel"; mkdir -p "$MNT/hazel/two"; sed -i "/^hazel/d" "$FAKE/mounts"');
    $run();
    $n = $notes()['shares']['two']['on']['hazel'] ?? null;
    $st->gone['hazel'] = true;
    $run(); [, $out] = $run();
    same('loss L3: a pool drops out during the run - its note stays, held from the next night on', [['h1', 'sub/h2'], $held], [$n['s'] ?? null, $errs()], $out);
    $back = function () use ($f, $mnt): void { exec('rm -rf ' . escapeshellarg("$mnt/hazel")); $f['back']('hazel'); };
    $back();
    $run();
    $n0 = $notes()['shares']['docs']['on']['maple'] ?? null;
    $hook('mv "$MNT/maple/docs" "$FAKE_TMP/aside/maple_docs"; mkdir "$MNT/maple/docs"; sed -i "/^maple.docs /d" "$FAKE/mounts"');
    [, $out] = $run();
    same('loss L3: … only the share\'s dataset, its pool stays - its note stays', [true, $n0], [$n0 !== null, $notes()['shares']['docs']['on']['maple'] ?? null], $out);
    $f['unlock']('maple/docs');
    $run();
    $n0 = $notes()['shares']['plain']['on']['disk1'] ?? null;
    $hook("echo '$mnt/disk1/plain' >\"\$FAKE/eio\"");
    [, $out] = $run();
    $a = $notes()['shares']['plain']['on']['disk1'] ?? null;
    @unlink("$fake/eio");
    file_put_contents("$fake/slow", "$mnt/disk1/plain");
    [, $out2] = $run();
    same('loss L3: a disk that can only give errors when the notes are written, one too slow to say - the note stays', [true, $n0, $n0], [$n0 !== null, $a, $notes()['shares']['plain']['on']['disk1'] ?? null], $out . $out2);
    unlink("$fake/slow");
    // … the same for an app's folder on the pool that drops out
    $f['settings']("[app \"web\"]\nkopia = yes\nfolder = appdata/web\n");
    $put('hazel/appdata/web/w1');
    $put('maple/appdata/web/w2');
    $run();
    $p0 = $notes()['paths']['appdata/web'] ?? null;
    $hook('mv "$MNT/hazel" "$FAKE_TMP/aside/hazel"; mkdir -p "$MNT/hazel/two"; sed -i "/^hazel/d" "$FAKE/mounts"');
    [, $out] = $run();
    $st->gone['hazel'] = true;
    [, $out2] = $run();
    same('loss L3: … an app\'s folder on it: known there still, its source held', [['hazel', 'maple'], ['hazel', 'maple'], ['part_gone hazel: appdata, two, web']],
        [$p0, (function ($l) { sort($l); return $l; })($notes()['paths']['appdata/web'] ?? []), array_values(preg_grep('/^part_/', $errs()[3]))], $out . $out2);
    $back();

    // L4: the first night after the update, the pool away, Docker has started the apps on empty folders of another pool
    $run();
    $k = $kopia('.apps_web');
    $loc = str_replace("[share \"appdata\"]\nmode = kopia\n", "[share \"appdata\"]\nmode = kopia\nlocations = hazel, maple\n", (string) file_get_contents("$data/settings.ini"), $c);
    file_put_contents("$data/settings.ini", $loc);
    unlink("$data/state/parts.json");
    $f['away']('hazel');
    $put('maple/appdata/web/fresh');
    unlink("$mnt/maple/appdata/pg/tb");
    unlink("$mnt/maple/appdata/pg/tc");
    $run(); [, $out] = $run(); [, $out2] = $run();
    same('loss L4: no notes, a pool of the apps\' share away - its apps are held on every night, the good dump stays, the pool is noted for their folders',
        [1, ['errors', 1, 0, ['part_gone hazel: appdata, web']], 3, true, true, $k], [$c, $errs(), $f['dump'](), in_array('hazel', $notes()['paths']['appdata/web'] ?? [], true),
         in_array('hazel', $notes()['paths']['appdata/pg'] ?? [], true), $kopia('.apps_web')], $out2);
    $f['back']('hazel');
    $put('maple/appdata/pg/tb');
    $put('maple/appdata/pg/tc');
    exec('rm -rf ' . escapeshellarg("$mnt/hazel/appdata") . ' ' . escapeshellarg("$mnt/maple/appdata/web"));
    $f['settings']();
    $run();

    // L5: a dataset of another pool, mounted into a share
    $put('maple/docs/old/o1');
    $st->zfs['birch'] = ['mp' => 'none', 'can' => 'on', 'guid' => '5149', 'key' => '-', 'on' => false];
    $st->zfs['birch/photos'] = ['mp' => "$mnt/maple/docs/old", 'can' => 'on', 'guid' => '5150', 'key' => '-', 'on' => true];
    $run();
    $k = $kopia('docs');
    $f['lock']('birch/photos');
    $st->gone['birch'] = true;
    $run(); [, $out] = $run();
    $a = [$errs(), $kopia('docs')];
    $run('--part-accept=ds:5150');
    [, $out2] = $run();
    $b = $errs();
    $st->gone = [];
    $f['unlock']('birch/photos');
    $run();
    same('loss L5: … its pool isn\'t imported - held, the click, back: a part like any other', [[['errors', 1, 0, ['part_gone birch/photos: docs']], $k], $ok, [$ok, []]],
        [$a, $b, [$errs(), $notes()['accepted'] ?? null]], $out . $out2);
    unset($st->zfs['birch/photos']);
    [, $out] = $run();
    same('loss L5: … its pool is here without it: destroyed, as before', $ok, $errs(), $out);
    unset($st->zfs['birch']);

    // L6: zfs list fails. 1.99.6 (audit engine-rest F3): the pool named is the one zfs names, not the first one imported (birch)
    @mkdir("$fake/kstat/maple", 0700, true);
    @mkdir("$fake/kstat/birch", 0700, true);
    file_put_contents("$fake/zfserr", "cannot open 'maple/docs': pool I/O is currently suspended\n");
    file_put_contents("$fake/zfsfail", "1\n");
    [, $out] = $run();
    $a = $errs();
    file_put_contents("$fake/zfsfail", "1\n2\n3\n4\n");
    $snaps = file_get_contents("$fake/snaps.txt");
    $n0 = $notes();
    @unlink("$fake/events");
    [$code, $out2] = $run();
    $s = $f['status']();
    same('loss L6: the list of datasets fails once - asked again; twice - the run ends before anything is stopped or written, with the pool\'s name',
        [$ok, [1, 'failed', 'zfs_silent', 'maple'], $snaps, $n0, false], [$a, [$code, $s['result'] ?? null, $s['message_code'] ?? $s['message'] ?? null, $s['message_params']['pool'] ?? null],
         file_get_contents("$fake/snaps.txt"), $notes(), is_file("$fake/events")], $out . $out2);
    unlink("$fake/zfsfail");
    // review C6: zfs names no pool, or a word that is no imported pool's name - a mounted dataset missing from the list names its
    // pool, as in 1.99.5; nothing mounted either: «a pool», never one guessed
    $pool = function (string $err, bool $mounted = true) use ($fake, $st, $run, $f): array {
        $on = array_map(fn ($z) => $z['on'], $st->zfs);
        $mounted || array_walk($st->zfs, function (&$z) { $z['on'] = false; });
        $err === '' ? @unlink("$fake/zfserr") : file_put_contents("$fake/zfserr", $err);
        file_put_contents("$fake/zfsfail", "1\n2\n3\n4\n");
        [$code, $out] = $run();
        foreach ($on as $n => $v) {
            $st->zfs[$n]['on'] = $v;
        }
        @unlink("$fake/zfsfail");
        @unlink("$fake/zfserr");
        $s = $f['status']();
        return [$code, $s['message_code'] ?? $s['message'] ?? null, $s['message_params']['pool'] ?? null, str_contains($out, 'birch') || str_contains($out, 'nosuch')];
    };
    same('loss L6: … zfs names no pool, or one not imported - the pool of a mounted dataset missing from the list; nothing mounted: «a pool»',
        [[1, 'zfs_silent', 'maple', false], [1, 'zfs_silent', 'maple', false], [1, 'zfs_silent_some', null, false]],
        [$pool(''), $pool("cannot open 'nosuch': no such pool\n"), $pool("cannot open 'nosuch': no such pool\n", false)]);
    rmdir("$fake/kstat/birch");
    $st->hide['maple/docs'] = true;
    [$code, $out] = $run();
    same('loss L6: a dataset mounted below /mnt isn\'t in the list - the same', [1, 'zfs_silent'], [$code, $f['status']()['message_code'] ?? $f['status']()['message'] ?? null], $out);
    $st->hide = [];
    $f['write']();
    file_put_contents("$fake/plainmounts", "/dev/md1p1 $mnt/disk1 xfs rw 0 0\n");
    file_put_contents("$fake/zfsfail", "1\n2\n3\n");
    [, $o] = runEnv(['bash', '-c', 'source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; inv_scan; echo "[$ZFS_BAD]${INV_BASES[*]}"'],
        ['UB_MOUNTS_FILE' => "$fake/plainmounts", 'UB_ZFS_KSTAT' => "$fake/none"] + $f['env'], 60);
    same('loss L6: a server without ZFS (zfs answers with an error, no pool) - nothing to say', '[]disk1', trim($o));
    unlink("$fake/zfsfail");

    // L7: nothing of a held share is thinned locally
    $st->fstype['disk2'] = 'btrfs';
    $f['settings']("[btrfs]\nmin_free_gb = 5\n");
    $df = fn (int $free) => file_put_contents("$fake/df", "Filesystem 1048576-blocks Used Available Capacity Mounted on\n/dev/md2p1 102400 1 " . $free * 1024 . " 1% /\n");
    $df(50);
    $put('disk2/two/b1');
    $run();
    $f['away']('hazel');
    @mkdir("$mnt/disk2/.btrfs-snap/20200101-0300", 0700, true);
    $c0 = $f['snaps']('maple/two');
    for ($i = 0; $i < 4; $i++) {
        [, $out] = $run();
    }
    $a = [$f['snaps']('maple/two') - $c0, $f['snaps']('maple/kids'), is_dir("$mnt/disk2/.btrfs-snap/20200101-0300")];
    $df(1);
    [, $out3] = $run();
    same('loss L7: … the disk almost full: the emergency brake still releases', [false, true], [is_dir("$mnt/disk2/.btrfs-snap/20200101-0300"), in_array('btrfs_brake', array_column($f['status']()['warning_items'] ?? [], 'code'), true)], $out3);
    $df(50);
    @mkdir("$mnt/disk2/.btrfs-snap/20200101-0300", 0700, true);
    $run('--part-accept=base:hazel');
    [, $out2] = $run();
    same('loss L7: the parts that are here keep every snapshot while the share is held (ZFS, the btrfs disk), other shares are thinned; after the click as ever',
        [[4, 2, true], [2, false]], [$a, [$f['snaps']('maple/two'), is_dir("$mnt/disk2/.btrfs-snap/20200101-0300")]], $out . $out2);
    $f['back']('hazel');
    unlink("$fake/df");
    $f['settings']();
    exec('rm -rf ' . escapeshellarg("$mnt/disk2"));
    $run();
    $run('--part-accept=base:disk2');
    [, $out] = $run();

    // L8: a dataset inside a share can't be mounted for the upload
    $k = $kopia('kids');
    file_put_contents("$fake/nomount", "maple/kids/secret\n");
    [, $out] = $run();
    same('loss L8: a dataset inside a share can\'t be mounted - the share isn\'t uploaded, an error', [$k, 'errors'], [$kopia('kids'), $errs()[0]], $out);
    unlink("$fake/nomount");
    $run();

    // L9: the notes of a server with many shares and disks are larger than one argument may be
    $big = $notes();
    for ($i = 0; $i < 60; $i++) {
        for ($d = 1; $d < 10; $d++) {
            $big['shares']["share$i"]['on']["disk$d"] = ['n' => 3, 'g' => '', 'id' => '', 's' => array_fill(0, 8, str_repeat("folder $i/", 8) . 'file')];
        }
    }
    file_put_contents("$data/state/parts.json", json_encode($big));
    $f['away']('hazel');
    [, $out] = $run('--part-accept=base:hazel');
    same('loss L9: the click with notes of more than 128 KB', [true, true, false], [filesize("$data/state/parts.json") > 200000, json_decode(trim($out), true)['ok'] ?? null, isset($notes()['shares']['two']['on']['hazel'])], $out);
    $f['back']('hazel');
    $run();

    // L12: a new pool or disk with the old name
    $k = $kopia('two');
    $new = function (string $b, string $id) use ($f, $st, $mnt, $tmp): void {
        $f['away']($b);
        unset($st->gone[$b]);
        @mkdir("$mnt/$b", 0700);
        if ($b === 'hazel') {
            $st->zfs['hazel']['guid'] = $id;
            $st->zfs['hazel/two'] = ['guid' => $id . '1'] + $st->zfs['hazel/two'];
            @mkdir("$mnt/hazel/two", 0700);
        } else {
            $st->uuid[$b] = $id;
        }
    };
    $new('hazel', '777');
    [, $out] = $run();
    $a = [$errs(), $f['held']()[0]['accept'] ?? null];
    $put('hazel/two/h1');
    $put('hazel/two/other');
    [, $out2] = $run();
    $b = $errs();
    $put('hazel/two/sub/h2');
    [, $out3] = $run();
    same('loss L12: a new, empty pool of the old name - held; with some of the files back too; with all of them it goes on by itself',
        [[$n = ['errors', 1, 0, ['part_new hazel: two']], true], $n, $ok, '777'], [$a, $b, $errs(), $notes()['shares']['two']['on']['hazel']['id'] ?? null], $out . $out2 . $out3);
    exec('rm -rf ' . escapeshellarg("$tmp/aside/hazel"));
    $new('hazel', '888');
    exec('cp -a ' . escapeshellarg("$tmp/aside/hazel/.") . ' ' . escapeshellarg("$mnt/hazel/"));
    [, $out] = $run();
    same('loss L12: formatted anew and filled again the same day - nothing to say', $ok, $errs(), $out);
    $new('disk1', 'uuid-other');
    $k = $kopia('plain');
    [, $out] = $run();
    $a = [$errs(), $kopia('plain')];
    $run('--part-accept=base:disk1');
    $put('disk1/plain/anew');
    [, $out2] = $run();
    same('loss L12: a disk formatted anew - held, after the click backed up as it is now', [[['errors', 1, 0, ['part_new disk1: plain']], $k], $ok, '1'],
        [$a, $errs(), array_slice(explode(' ', $kopia('plain')), -1)[0]], $out . $out2);
    unlink("$mnt/disk1/plain/anew");
    [, $out] = $run();
    same('loss L12: emptied by the mover or the user, the same disk - never held', $ok, $errs(), $out);
    same('loss: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** What the second review's breakages showed untested (2026-12-08): the notes of the apps' folders, one click for one part only, the
 *  backup place, canmount=noauto, half a share, the second look at a disk that slept */
function testPartsKept(): void
{
    if (posix_getuid() !== 0) {
        check('parts kept: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('kept');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'data' => $data, 'tmp' => $tmp, 'fake' => $fake, 'st' => $st, 'notes' => $notes, 'kopia' => $kopia, 'put' => $put] = $f;
    $ok = ['ok', 0, 0, []];
    $why = fn () => $f['status']()['kopia']['skipped_why'] ?? null;

    // a disk that sleeps when the notes are written and is awake after the uploads: noted whole at the run's end
    $st->sleep['disk1'] = 1;
    file_put_contents("$fake/upload", "sed -i 's/spundown=\"1\"/spundown=\"0\"/' \"\$FAKE/disks.ini\"\n");
    [, $out] = $run();
    same('kept: a disk that slept at the first note, awake after Kopia read it - noted with its files and its id', [2, 'uuid-disk1', ['p1', 'p2']],
        (fn ($n) => [$n['n'] ?? null, $n['id'] ?? null, $n['s'] ?? null])($notes()['shares']['plain']['on']['disk1'] ?? []), $out);
    unlink("$fake/upload");
    $st->sleep = [];

    // half of a share on two pools can't be mounted
    $k = $kopia('two');
    file_put_contents("$fake/nomount", "hazel/two\n");
    [, $out] = $run();
    same('kept: one of a share\'s two pools can\'t be mounted for the upload - the share isn\'t uploaded, an error', ['errors', $k], [$errs()[0], $kopia('two')], $out);
    unlink("$fake/nomount");
    $run();

    // the apps' folders: web lies on hazel, notes and the database on maple; hazel goes, Docker starts web on a new folder of maple
    $f['settings']("[app \"web\"]\nkopia = yes\nfolder = appdata/web\n[app \"notes\"]\nkopia = yes\nfolder = appdata/notes\n");
    $put('hazel/appdata/web/w1');
    $put('hazel/appdata/web/w2');
    $put('maple/appdata/notes/n1');
    $run(); $run();
    $k = [$kopia('.apps_web'), $notes()['paths']['appdata/web'] ?? null];
    $f['away']('hazel');
    $put('maple/appdata/web/fresh');
    $n0 = substr_count((string) @file_get_contents("$fake/events"), "dump\n");
    $said = [];
    for ($i = 0; $i < 3; $i++) {
        [, $out] = $run();
        $said[json_encode([$errs(), $why()])] = 1;
    }
    $l = $notes()['paths']['appdata/web'] ?? [];
    sort($l);
    same('kept: an app\'s folder was on the pool that is away, Docker started it anew on another one - held every night, its pool still noted; nothing held of the apps that lie elsewhere',
        [['2 2', ['hazel']], [json_encode([['errors', 1, 0, ['part_gone hazel: appdata, two, web']], ['app:web' => 'part_missing', 'appdata' => 'part_missing', 'two' => 'part_missing']])], '2 2', ['hazel', 'maple'], $n0 + 3],
        [$k, array_keys($said), $kopia('.apps_web'), $l, substr_count((string) @file_get_contents("$fake/events"), "dump\n")], $out);
    exec('rm -rf ' . escapeshellarg("$mnt/maple/appdata/web") . ' ' . escapeshellarg("$mnt/maple/appdata/notes"));
    $f['back']('hazel');
    exec('rm -rf ' . escapeshellarg("$mnt/hazel/appdata"));
    $f['settings']();
    $st->zfs['maple/docs']['can'] = 'noauto';
    [, $out] = $run();
    same('kept: everything back - nothing to say', $ok, $errs(), $out);

    // a pool, a disk and two datasets away at once: a click is for one of them
    $f['away']('hazel');
    $f['away']('disk1');
    $f['lock']('maple/docs', 'unmounted');
    $f['lock']('maple/kids/secret');
    $k = [$kopia('plain'), $kopia('docs')];
    [, $out] = $run();
    same('kept: … a dataset with canmount=noauto that isn\'t mounted is missing like any other',
        ['errors', 4, 0, ['part_gone disk1: plain', 'part_gone hazel: two', 'part_locked maple/kids/secret: kids', 'part_unmounted maple/docs: docs']], $errs(), $out);
    $run('--part-accept=base:hazel');
    $on = array_map(fn ($x) => array_keys($x['on']), $notes()['shares'] ?? []);
    [, $out] = $run();
    same('kept: the click on one pool forgets that one only - the disk stays noted and its share held', [['maple'], ['disk1'], ['maple']], [$on['two'] ?? null, $on['plain'] ?? null, $on['kids'] ?? null]);
    same('kept: … the next run', ['errors', 3, 0, ['part_gone disk1: plain', 'part_locked maple/kids/secret: kids', 'part_unmounted maple/docs: docs']], $errs(), $out);
    $run('--part-accept=ds:' . crc32('maple/kids/secret'));
    [, $out] = $run();
    same('kept: the click on one dataset accepts that one only', [['errors', 2, 0, ['part_gone disk1: plain', 'part_unmounted maple/docs: docs']], ['ds:' . crc32('maple/kids/secret')], $k],
        [$errs(), array_keys($notes()['accepted'] ?? []), [$kopia('plain'), $kopia('docs')]], $out);
    $f['back']('hazel');
    $f['back']('disk1');
    $f['unlock']('maple/docs');
    $f['unlock']('maple/kids/secret');
    $run();

    // a dataset accepted once, later chosen as the backup place: its empty folder is none
    $n = $notes();
    $n['accepted'] = ['ds:' . crc32('maple/UnraidSecretaryOffice') => 1];
    file_put_contents("$data/state/parts.json", json_encode($n));
    $f['lock']('maple/UnraidSecretaryOffice');
    [$code, $out] = $run();
    same('kept: the backup place on a missing dataset that was accepted - the run ends, nothing is written into the empty folder', [1, 'place_part_missing', []],
        [$code, $f['status']()['message_code'] ?? $f['status']()['message'] ?? null, array_values(array_diff(scandir("$mnt/maple/UnraidSecretaryOffice"), ['.', '..']))], $out);
    same('kept: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** Sleeping disks: what a share has on them is never looked at for this, neither to find out what is missing nor for the notes.
 *  What parts.sh looks at is read from bash's own trace: every test and every command, not only find */
function testPartsSleep(): void
{
    if (posix_getuid() !== 0) {
        check('parts sleep: backup.sh runs as root only — not run here', true);
        return;
    }
    $ok = ['ok', 0, 0, []];
    foreach (['wake', 'skip'] as $mode) {
        $f = partsFixture("sleep$mode", ['general' => "asleep_pools = $mode\n"]);
        $f['put']('disk2/plain/z');
        $f['put']('disk2/two/z');
        $f['run']();
        $n0 = $f['notes']()['shares'] ?? null;
        $f['st']->sleep['disk2'] = 1;
        // new files elsewhere: the notes of the other places are taken anew
        $f['put']('disk1/plain/new');
        $f['put']('maple/two/new');
        [$looks, $out] = $f['traced']('disk2');
        [$maple] = $f['traced']('maple');
        same("sleep $mode: nothing is missing - no look at the sleeping disk, also for the notes; what was noted of it stays (the test sees the looks at others)",
            [$f['errs']()[1], [], $n0['plain']['on']['disk2'] ?? 'x', 3, true], [0, $looks, $f['notes']()['shares']['plain']['on']['disk2'] ?? null, $f['notes']()['shares']['plain']['on']['disk1']['n'] ?? null, count($maple) > 5], $out);
        $f['away']('disk1');
        [$looks, $out] = $f['traced']('disk2');
        same("sleep $mode: a disk missing - held without a look at the sleeping one", ['part_gone disk1: plain', []], [$f['errs']()[3][0] ?? null, $looks], $out);
        [$looks, $out] = $f['traced']('disk2', '--part-look');
        $looks = array_values(array_filter($looks, fn (string $l) => !str_contains($l, 'inv_scan ')));     // the inventory every check makes
        same("sleep $mode: the page's own look asks no more of it than the inventory", [['ok' => true, 'held' => 1, 'solved' => 0], []], [json_decode(trim($out), true), $looks], $out);
        exec('rm -rf ' . escapeshellarg($f['tmp']));
    }
    // a package inside an app's folder: is it below a dataset that isn't mounted? Others are asked - a sleeping one only if the run may wake it
    foreach (['wake' => [true, true], 'skip' => [false, true]] as $mode => [$looked, $awake]) {
        $f = partsFixture("below$mode", ['general' => "asleep_pools = $mode\n"]);
        $f['put']('disk2/appdata/pg/x');
        $f['lock']('maple/appdata/pg');
        $f['st']->sleep['disk2'] = 1;
        $f['write']();
        $sh = 'source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; load_settings >/dev/null 2>&1; inv_scan; parts_unmounted; parts_below "$UB_MNT/user/appdata/pg" && echo below || echo free';
        [, $a] = runEnv(['bash', '-c', $sh], $f['env'], 60);
        unset($f['st']->sleep['disk2']);
        $f['write']();
        [, $b] = runEnv(['bash', '-c', $sh], $f['env'], 60);
        same("sleep $mode: another disk has that folder - known when it is awake or may be woken, else nothing is written", [$looked ? 'free' : 'below', $awake ? 'free' : 'below'], [trim($a), trim($b)]);
        exec('rm -rf ' . escapeshellarg($f['tmp']));
    }
}

/** A Kopia source goes up whole or not at all, and what is inside something left out is left out too (the second review of 1.99.4,
 *  2026-12-08: M1, M2, M3, the rest of L12). Up to then the good states aged out behind sources with nothing but their package */
function testPartsWhole(): void
{
    if (posix_getuid() !== 0) {
        check('parts whole: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('whole');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'data' => $data, 'tmp' => $tmp, 'fake' => $fake, 'st' => $st, 'notes' => $notes, 'kopia' => $kopia, 'put' => $put] = $f;
    $ok = ['ok', 0, 0, []];
    $ds = fn (string $n, string $can = 'on') => $st->zfs[$n] = ['mp' => "$mnt/$n", 'can' => $can, 'guid' => (string) crc32($n), 'key' => '-', 'on' => true];
    $said = fn () => array_column(array_filter($f['status']()['warning_items'] ?? [], fn ($w) => $w['code'] === 'share_unmounted'), 'params');
    $results = fn () => array_map(fn ($r) => $r['result'] ?? null, array_intersect_key((json_decode((string) file_get_contents("$data/state/results.json"), true)['kopia'] ?? []), ['app:notes' => 1, 'app:photos' => 1, 'appdata' => 1, 'docs' => 1]));
    $items = "[app \"notes\"]\nkopia = yes\nfolder = appdata/notes\n[app \"photos\"]\nkopia = yes\nfolder = appdata/photos\nfolder = docs/a\n";

    // M1: one dataset of the apps' share can't be mounted for the upload
    foreach (['maple/appdata/notes', 'maple/appdata/notes/db'] as $n) {
        $ds($n);
        $put("$n/f");
    }
    $put('maple/appdata/photos/p1');
    $f['settings']($items);
    $run();
    [, $out] = $run();
    $k = [$kopia('.apps_notes'), $kopia('.apps_photos'), $kopia('appdata')];
    same('whole M1: before - everything goes up', [$ok, ['2 2', '2 2']], [$errs(), [$k[0], $k[1]]], $out);
    foreach (['kopia' => 'appdata, notes, photos', 'snapshot' => 'notes, photos'] as $mode => $of) {
        $f['settings']($items, ['appdata' => $mode]);
        file_put_contents("$fake/nomount", "maple/appdata/notes/db\n");
        $docs = count(explode(' ', $kopia('docs')));
        [, $o1] = $run();
        $a = [$errs(), $said(), $results()];
        for ($i = 0; $i < 3; $i++) {
            [, $o2] = $run();
        }
        $r = ($mode === 'kopia' ? ['appdata' => 'failed'] : []) + ['app:notes' => 'failed', 'app:photos' => 'failed', 'docs' => 'ok'];
        ksort($r);
        ksort($a[2]);
        same("whole M1: a dataset in it can't be mounted, appdata on «{$mode}» - neither the share nor any app in it goes up, four nights: their good states stay; one error with all their names, the rest goes on",
            [['errors', 1, 1, ['share_unmounted']], [['share' => 'appdata', 'sources' => $of]], $r, $k, true],
            [$a[0], array_values($a[1]), array_intersect_key($a[2], $r), [$kopia('.apps_notes'), $kopia('.apps_photos'), $kopia('appdata')], count(explode(' ', $kopia('docs'))) >= $docs], $o1 . $o2);
        unlink("$fake/nomount");
        $f['settings']($items);
        [, $out] = $run();
        same('whole M1: … it can again - everything goes up', [$ok, '2'], [$errs(), substr($kopia('.apps_notes'), -1)], $out);
        $run();
        $run();
        $k = [$kopia('.apps_notes'), $kopia('.apps_photos'), $kopia('appdata')];
    }
    // only the app's own source: the bind of its folder, of the dataset inside it, or of one of two folders fails
    foreach ([['notes', 'appdata/notes', 0, 'photos'], ['notes', 'appdata/notes/db', 0, 'photos'], ['photos', 'docs/a', 1, 'notes']] as [$app, $part, $i, $other]) {
        file_put_contents("$fake/nobind", "$mnt/addons/UnraidSecretaryOffice/snapshots/.apps/$app/$part");
        $k = [$kopia('.apps_notes'), $kopia('.apps_photos')];
        [, $out] = $run();
        same("whole M1: the folder $part can't be put into the own source of $app - it stays out whole, the others go up", ['errors', $k[$i], 'failed', 'ok', 'ok'],
            [$errs()[0], $kopia(".apps_$app"), $results()["app:$app"] ?? null, $results()["app:$other"] ?? null, $results()['appdata'] ?? null], $out);
        unlink("$fake/nobind");
    }
    // … or the folder can't be read in the snapshot: not the same as an empty one
    file_put_contents("$tmp/bin/ls", "#!/bin/bash\n[[ -s \"\$FAKE/nols\" && \"\${@: -1}\" == \"\$(cat \"\$FAKE/nols\")\" ]] && exit 2\nexec " . trim((string) shell_exec('command -v ls')) . " \"\$@\"\n");
    chmod("$tmp/bin/ls", 0755);
    file_put_contents("$fake/nols", "$mnt/addons/UnraidSecretaryOffice/snapshots/docs/a");
    $k = $kopia('.apps_photos');
    [, $out] = $run();
    same("whole M1: the folder docs/a can't be read in the snapshot - the own source of photos stays out whole, the others go up", ['errors', $k, 'failed', 'ok'],
        [$errs()[0], $kopia('.apps_photos'), $results()['app:photos'] ?? null, $results()['app:notes'] ?? null], $out);
    unlink("$fake/nols");
    // a folder of it in a share that isn't backed up is the user's word: the rest goes up as ever
    $f['settings']($items, ['docs' => 'off']);
    [, $out] = $run();
    same('whole M1: a folder in a share that is off - the rest of the app (one file) goes up, with a warning', ['warnings', 1], [$errs()[0], (int) substr($kopia('.apps_photos'), -1)], $out);
    $f['settings']($items);
    $run();

    // a share read live: a disk of it that dropped out since the run looked would go up as deleted
    $put('disk2/plain/p9');
    $run();
    $p = $kopia('plain');
    file_put_contents("$fake/hook", 'mv "$MNT/disk2" "$FAKE_TMP/aside/disk2"; sed -i "/ .*disk2 /d" "$FAKE/mounts"; rm -f "$FAKE/hook"' . "\n");
    [, $out] = $run();
    same('whole M1: a disk of a share read live drops out during the run - the share isn\'t uploaded', [['share_unmounted'], [['share' => 'plain', 'sources' => 'plain']], $p], [$errs()[3], array_values($said()), $kopia('plain')], $out);
    exec('rm -rf ' . escapeshellarg("$mnt/disk2") . ' ' . escapeshellarg("$tmp/aside/disk2"));
    unlink("$data/state/parts.json");        // the disk is gone for good
    $run();

    // M2: put away by Ms. Dustdevil, with a dataset inside; a left-out one with one inside beside one whose name only begins the same
    $trash = 'maple/appdata/.UnraidSecretaryOffice-trash-20261208-120000-';
    foreach ([$trash . 'old', $trash . 'old/db', $trash . 'my app', $trash . 'my app/in side', 'maple/appdata/b', 'maple/appdata/b/in', 'maple/appdata/bc', 'maple/appdata/b c', 'maple/appdata/b c/in'] as $n) {
        $ds($n);
        $put("$n/f");
    }
    $st->zfs['maple/other'] = ['mp' => "$mnt/maple/appdata/b/other", 'can' => 'on', 'guid' => '777001', 'key' => '-', 'on' => true];      // inside by its mount point only
    $put('maple/appdata/b/other/o');
    $ex = fn () => file_put_contents("$data/settings.ini", str_replace("[share \"appdata\"]\nmode = kopia\n", "[share \"appdata\"]\nmode = kopia\nexclude_dataset = maple/appdata/b\n", (string) file_get_contents("$data/settings.ini")));
    $ex();
    $s0 = [$kopia('.apps_notes'), $kopia('appdata')];
    partsMountAsZfs($tmp);
    [, $out] = $run();
    $z = array_unique(preg_replace('/@.*/', '', preg_grep('#/(old|my app|b|bc|b c|other)(/|@)#', array_map('trim', @file("$fake/snaps.txt") ?: []))));
    sort($z);
    same('whole M2: what is put away or left out stays out with all that is inside it, also with blanks - no word, everything else goes up; «bc» and «b c» are not inside «b»',
        [$ok, ['maple/appdata/b c', 'maple/appdata/b c/in', 'maple/appdata/bc'], true, '2'],
        [$errs(), $z, $kopia('appdata') !== $s0[1], substr($kopia('.apps_notes'), -1)], $out);
    // mounted, but never in a snapshot of ours (canmount=noauto), with one inside: that one only locally, as ever - the share goes up
    $ds('maple/appdata/par', 'noauto');
    $ds('maple/appdata/par/kid');
    $put('maple/appdata/par/kid/k');
    [, $out] = $run();
    same('whole M2: a dataset inside a mounted one with canmount=noauto - a warning, its local snapshot; the share and its apps go up', [['warnings', 0, 1, []], true, '2'],
        [$errs(), str_contains((string) file_get_contents("$fake/snaps.txt"), 'maple/appdata/par/kid@'), substr($kopia('.apps_notes'), -1)], $out);
    unset($st->zfs['maple/other']);
    foreach (array_keys($st->zfs) as $n) {
        if (preg_match('#^maple/appdata/(\.Un|b|par)#', $n)) {
            unset($st->zfs[$n]);
            exec('rm -rf ' . escapeshellarg("$mnt/$n"));
        }
    }
    // a VM set to off whose dataset has others inside: only its own is left out (testPartsVmOff has the run); locked, they are waited for
    // only when a VM that is backed up lies there
    foreach (['maple/domains/Off', 'maple/domains/Off/in', 'maple/domains/Off/On', 'maple/domains/Offside'] as $n) {
        $ds($n);
        $put("$n/v");
    }
    $st->zfs['maple/invm'] = ['mp' => "$mnt/maple/domains/Off/invm", 'can' => 'on', 'guid' => '777002', 'key' => '-', 'on' => true];
    @mkdir("$mnt/maple/domains/Off/invm", 0700);
    $f['settings']("[vm \"Off\"]\nmode = off\n[vm \"On\"]\nmode = snapshot\n");
    $f['write']();
    $vm = 'source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; load_settings >/dev/null 2>&1; apply_settings >/dev/null 2>&1; inv_scan; '
        . 'VM_NAMES=( Off On ); VM_OWN_DS[Off]=maple/domains/Off; VM_OWN_DS[On]=maple/domains/Off/On; '
        . 'VM_DISKS[Off]="hdc|$UB_MNT/user/domains/Off/v|maple|zfs|maple/domains/Off|domains"; VM_DISKS[On]="hdc|$UB_MNT/user/domains/Off/On/v|maple|zfs|maple/domains/Off/On|domains"; ';
    [, $o] = runEnv(['bash', '-c', $vm . 'plan_build; printf "%s\n" "${!PLAN_EXCL[@]}" | sort; echo --; printf "%s\n" "${PLAN_ZFS[@]}" | grep "domains/\|invm" | sort'], $f['env'], 60);
    same('whole M2: a VM set to off - its own dataset is left out, nothing else: what is inside it keeps its local snapshot',
        "maple/domains/Off\n--\nmaple/domains/Off/On\nmaple/domains/Off/in\nmaple/domains/Offside\nmaple/invm", trim($o));
    unset($st->zfs['maple/invm']);
    foreach (['in', 'On'] as $n) {
        $st->zfs["maple/domains/Off/$n"]['on'] = false;
        $st->zfs["maple/domains/Off/$n"]['key'] = 'unavailable';
        file_put_contents("$fake/snaps.txt", "maple/domains/Off/$n@uso-backup-20261201-0300\n", FILE_APPEND);
    }
    $f['write']();
    [, $o] = runEnv(['bash', '-c', $vm . 'parts_look; for k in "${PART_LIST[@]}"; do echo "${PART_NAME[$k]}"; done'], $f['env'], 60);
    same('whole M2: … both locked - only the one of the VM that is backed up is waited for', 'maple/domains/Off/On', trim($o));
    // the VM that is off lies in a plain folder, not in a dataset of its own: what is in that folder is backed up as ever, so it is waited for
    $ds('maple/domains/plain/data');
    $put('maple/domains/plain/data/d');
    $f['write']();
    $vm2 = strtr($vm, ['VM_OWN_DS[Off]=maple/domains/Off' => 'VM_OWN_DS[Off]=', 'user/domains/Off/v|maple|zfs|maple/domains/Off|' => 'user/domains/plain/v|maple|zfs|maple/domains|']);
    [, $o] = runEnv(['bash', '-c', $vm2 . 'plan_build; printf "%s\n" "${PLAN_ZFS[@]}" | grep plain'], $f['env'], 60);
    $st->zfs['maple/domains/plain/data']['on'] = false;
    $st->zfs['maple/domains/plain/data']['key'] = 'unavailable';
    file_put_contents("$fake/snaps.txt", "maple/domains/plain/data@uso-backup-20261201-0300\n", FILE_APPEND);
    $f['write']();
    [, $o2] = runEnv(['bash', '-c', $vm2 . 'parts_look; for k in "${PART_LIST[@]}"; do echo "${PART_NAME[$k]}"; done | grep plain'], $f['env'], 60);
    same('whole M2: a dataset in the plain folder of a VM set to off - in the plan, and waited for once it is locked', ['maple/domains/plain/data', 'maple/domains/plain/data'], [trim($o), trim($o2)]);
    foreach (['Off', 'Off/in', 'Off/On', 'Offside', 'plain/data'] as $n) {
        unset($st->zfs["maple/domains/$n"]);
    }
    exec('rm -rf ' . escapeshellarg("$mnt/maple/domains/Off") . ' ' . escapeshellarg("$mnt/maple/domains/Offside") . ' ' . escapeshellarg("$mnt/maple/domains/plain"));

    // what Mr. Restori put aside (renamed, its own key not given after a restart) is nothing to wait for - the folder itself is
    $f['settings']($items);
    $run();
    foreach (['maple/kids/secret.aside-20261207-101500', 'maple/kids/secret.putback-20261207-111500'] as $n) {
        $ds($n);
        @mkdir("$mnt/$n", 0700);
        $f['lock']($n);
        file_put_contents("$fake/snaps.txt", "$n@uso-backup-20261206-0300\n", FILE_APPEND);
    }
    [, $out] = $run();
    $a = $errs();
    $f['lock']('maple/kids/secret');
    [, $out2] = $run();
    same('whole: a locked dataset Mr. Restori put aside holds nothing, the one in its place does', [$ok, ['errors', 1, 0, ['part_locked maple/kids/secret: kids']]], [$a, $errs()], $out . $out2);
    $f['unlock']('maple/kids/secret');
    unset($st->zfs['maple/kids/secret.aside-20261207-101500'], $st->zfs['maple/kids/secret.putback-20261207-111500']);

    // M3: the first night after the update the apps' own datasets are locked, and hazel has filled folders of the same name
    unset($st->zfs['maple/appdata/notes/db']);      // a plain folder of notes from here on
    $pg = "[app \"notes\"]\nkopia = yes\nfolder = appdata/notes\n[app \"pg\"]\nkopia = yes\nfolder = appdata/pg\n";
    foreach (['the app\'s own dataset' => ['maple/appdata/notes', 'maple/appdata/pg'], 'the dataset of the whole share' => ['maple/appdata']] as $what => $locked) {
        $f['settings']($pg);
        $run();
        $run();
        [, $out] = $run();
        $k = [$kopia('.apps_notes'), $kopia('.apps_pg'), $f['dump']()];
        unlink("$data/state/parts.json");
        foreach ($locked as $n) {
            $f['lock']($n);
        }
        $put('hazel/appdata/notes/anew');
        $put('hazel/appdata/pg/anew');
        $n = [];
        for ($i = 1; $i <= 3; $i++) {
            [, $out] = $run();
            $n[$i] = [$errs()[0], $errs()[1], [$kopia('.apps_notes'), $kopia('.apps_pg'), $f['dump']()], in_array('maple', $notes()['paths']['appdata/notes'] ?? [], true),
                      !array_filter($f['status']()['warning_items'] ?? [], fn ($w) => str_starts_with($w['code'], 'part_') && ($w['params']['sources'] ?? '') === '')];
        }
        $want = ['errors', count($locked), $k, true, true];
        same("whole M3: no notes yet, $what locked, filled folders of that name on another pool - held on nights 1, 2 and 3: the states and the dump stay", [1 => $want, 2 => $want, 3 => $want], $n, $out);
        foreach ($locked as $n) {
            $f['unlock']($n);
        }
        exec('rm -rf ' . escapeshellarg("$mnt/hazel/appdata"));
        [, $out] = $run();
        same("whole M3: … unlocked - everything goes up again ($what)", [$ok, substr($k[0], -1), substr($k[1], -1), 3, ['maple']],
            [$errs(), substr($kopia('.apps_notes'), -1), substr($kopia('.apps_pg'), -1), $f['dump'](), $notes()['paths']['appdata/notes'] ?? null], $out);
    }

    // the rest of L12: two top folders only - a restore onto a new pool of the same name, in the order of the names
    $names = [];
    foreach (['Movies', 'Series'] as $d) {
        for ($i = 10; $i < 30; $i++) {
            $names[] = "two/$d/F$i/film";
        }
    }
    foreach ($names as $n) {
        $put("hazel/$n");
    }
    $run();
    $noted = $notes()['shares']['two']['on']['hazel']['s'] ?? [];
    $f['away']('hazel');
    unset($st->gone['hazel']);
    $st->zfs['hazel']['guid'] = '4242';
    $st->zfs['hazel/two']['guid'] = '42421';
    mkdir("$mnt/hazel/two", 0700, true);
    foreach (['two/h1', 'two/sub/h2'] as $n) {
        $put("hazel/$n");
    }
    $got = [];
    foreach ($names as $i => $n) {
        $put("hazel/$n");
        if (in_array($i, [19, 20, 38, 39], true)) {
            [, $out] = $run();
            $got[$i + 1] = $errs()[0];
        }
    }
    same('whole L12: 20, 21 and 39 of 40 files back on a new pool of the old name - still held; all of them: it goes on', [6, [20 => 'errors', 21 => 'errors', 39 => 'errors', 40 => 'ok']], [count($noted), $got], implode(' ', $noted) . $out);
    same('whole: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A copy made with zfs send (syncoid and the like) that stays unmounted or locked in a backed-up share carries the engine's
 *  snapshots. 2.87.3 (audit 1990, engine-parts «simplify» 1): no guess any more whether it is one - held like any dataset that
 *  carries them, until the click; the click lasts while it stays unmounted. Up to 2.87.2 a guess (parts_copy, the notes' «copies»)
 *  let some through without the click; an old file's «copies» are read and dropped */
function testPartsCopy(): void
{
    if (posix_getuid() !== 0) {
        check('parts copy: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('copy');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'fake' => $fake, 'st' => $st, 'notes' => $notes, 'data' => $data] = $f;
    $ok = ['ok', 0, 0, []];
    $held = ['errors', 1, 0, ['part_locked hazel/two/copy: two']];
    $guid = fn (string $snap) => trim((string) shell_exec('cksum <<<' . escapeshellarg($snap) . " | cut -d' ' -f1"));
    // the copy of maple/docs in the share two, with the snapshot of the run $ts, the original's (zfs send)
    $copy = function (string $ts) use ($st, $mnt, $fake, $guid): void {
        @mkdir("$mnt/hazel/two/copy", 0700);
        $st->zfs['hazel/two/copy'] = ['mp' => "$mnt/hazel/two/copy", 'can' => 'on', 'guid' => '9001', 'key' => 'unavailable', 'on' => false];
        file_put_contents("$fake/snaps.txt", preg_replace('#^hazel/two/copy@.*\n#m', '', (string) file_get_contents("$fake/snaps.txt")) . "hazel/two/copy@uso-backup-$ts\n");
        file_put_contents("$fake/snapguid", "hazel/two/copy@uso-backup-$ts\t" . $guid("maple/docs@uso-backup-$ts") . "\n");
    };
    [, , $ts] = $run();
    $copy($ts);
    // a parts.json of 2.87.2 that names it a copy (1.99.7 let it through without a click): the first run after the update takes
    // it as clicked (interaction review 6: no new hold after the update), says so once, and writes the notes without «copies»
    $old = $notes();
    file_put_contents("$data/state/parts.json", json_encode($old + ['copies' => ['9001' => (string) crc32('maple/docs')]]));
    $said = fn (string $o) => substr_count($o . (string) @file_get_contents("$data/logs/latest.log"), 'made with zfs send, which an older version let through without a click');
    [$code, $out] = $run();
    $first = [$code, $errs(), $f['held'](), $f['kopia']('two') !== '3', array_keys($notes()['accepted'] ?? []), array_key_exists('copies', $notes()), $said($out) > 0];
    [, $out2] = $run();
    same('copy (2.87.3, interaction review 6): the old notes\' «copies» of a copy 1.99.7 let through (its original mounted) - accepted as if clicked on the first run: no hold, no error, two uploaded; said once in the log, the notes without «copies»',
        [[0, $ok, [], true, ['ds:9001'], false, true], $ok, 0], [$first, $errs(), $said($out2)], $out . $out2);
    $run('--part-accept=ds:9001');
    $a = [];
    for ($i = 0; $i < 4; $i++) {
        [, $out] = $run();
        $a[] = $errs();
    }
    same('copy: … the click - from then on every run goes on, while it stays unmounted (also once the original\'s snapshot it carries has aged out)',
        [[$ok, $ok, $ok, $ok], false, ['ds:9001']], [$a, str_contains((string) file_get_contents("$fake/snaps.txt"), "maple/docs@uso-backup-$ts"), array_keys($notes()['accepted'] ?? [])], $out);
    // the original isn't there: it is held, the copy stays accepted
    $f['lock']('maple/docs');
    [, $out] = $run();
    $a = $errs();
    $f['unlock']('maple/docs');
    [, $out2] = $run();
    same('copy: … its original locked - the original held, the copy still accepted; the original back - on', [['errors', 1, 0, ['part_locked maple/docs: docs']], $ok], [$a, $errs()], $out . $out2);
    // it is mounted: from then on a part of the share like any other, the yes gone
    $st->zfs['hazel/two/copy']['on'] = true;
    $st->zfs['hazel/two/copy']['key'] = '-';
    $f['put']('hazel/two/copy/c1');
    [, $out] = $run();
    $a = [$errs(), array_keys($notes()['accepted'] ?? []), isset($notes()['ds']['9001'])];
    $f['lock']('hazel/two/copy');
    [, $out2] = $run();
    same('copy: mounted once and backed up - a real part, held when it is locked again', [[$ok, [], true], $held], [$a, $errs()], $out . $out2);

    // without notes (the first run after the update), or with notes that don't know it: the engine's snapshots say it was backed up
    $fresh = function () use ($st, $data, $run): string {
        unset($st->zfs['hazel/two/copy']);
        @unlink("$data/state/parts.json");
        return $run()[2];
    };
    $ts = $fresh();
    $copy($ts);
    unlink("$data/state/parts.json");
    [, $out] = $run();
    same('copy: no notes yet (the first run after the update) - held, one click', [$held, true], [$errs(), $f['held']()[0]['accept'] ?? null], $out);
    $run('--part-accept=ds:9001');
    [, $out] = $run();
    same('copy: … the click settles it', $ok, $errs(), $out);
    $ts = $fresh();
    $copy($ts);
    $f['lock']('maple/docs');
    // … an old file's «copies» naming it count only while the original is mounted (as 1.99.7 asked): not now
    file_put_contents("$data/state/parts.json", json_encode($notes() + ['copies' => ['9001' => (string) crc32('maple/docs')]]));
    [, $out] = $run();
    same('copy: the original isn\'t mounted either - both held (also with an old file\'s «copies»)', ['errors', 2, 0, ['part_locked hazel/two/copy: two', 'part_locked maple/docs: docs']], $errs(), $out);
    // known from the notes alone
    $f['unlock']('maple/docs');
    $fresh();
    file_put_contents("$fake/snaps.txt", preg_replace('#^maple/docs@.*\n#m', '', (string) file_get_contents("$fake/snaps.txt")));
    $f['lock']('maple/docs');
    [, $out] = $run();
    same('copy: a dataset the notes know, not one snapshot left on it (all deleted by hand) - held', ['errors', 1, 0, ['part_locked maple/docs: docs']], $errs(), $out);
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** 1.99.6 (audit engine-parts F1): a stale copy of a share mounted at its place - on top of the original (zfs mount -O, a second
 *  pool's datasets mounted at boot), or alone - went up as the share with the result «ok». A dataset the notes know is never a copy
 *  left alone: covered or not mounted, its share is held, and the click still lets the user go on with what is mounted there */
function testPartsCover(): void
{
    if (posix_getuid() !== 0) {
        check('parts cover: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('cover');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'st' => $st, 'tmp' => $tmp, 'kopia' => $kopia, 'held' => $held, 'snaps' => $snaps, 'put' => $put, 'notes' => $notes,
     'status' => $status, 'data' => $data] = $f;
    $ok = ['ok', 0, 0, []];
    [, $out] = $run();
    same('cover: the share whole before', [$ok, '3'], [$errs(), $kopia('docs')], $out);
    // the stale copy (two of the three files) mounted on top of the original, at its place: what shows there is the copy's
    rename("$mnt/maple/docs/3", "$tmp/aside/docs-3");
    $st->zfs['hazel/docsold'] = ['mp' => "$mnt/maple/docs", 'can' => 'on', 'guid' => '9101', 'key' => '-', 'on' => true];
    $before = $snaps('maple/docs');
    [, $out] = $run();
    $h = $held();
    same('cover: the original mounted under a stale copy - the share is held (covered), nothing of it uploaded, its snapshots kept; the click offered',
        [['errors', 1, 0, ['part_covered maple/docs: docs']], '3', $before, ['covered', true, ['docs']]],
        [$errs(), $kopia('docs'), $snaps('maple/docs'), [$h[0]['why'] ?? null, $h[0]['accept'] ?? null, $h[0]['sources'] ?? null]], $out);
    check('cover: … the log names the dataset on top of it', str_contains($out, 'Another dataset, hazel/docsold, is mounted over the dataset maple/docs'), $out);
    $w = array_values(array_filter($status()['warning_items'] ?? [], fn ($x) => $x['code'] === 'part_covered'));
    same('cover (review I3): the one on top named for the page and the warning (over)', ['hazel/docsold', 'hazel/docsold'], [$h[0]['over'] ?? null, $w[0]['params']['over'] ?? null], $out);
    // only the copy mounted: the original is known, so not a copy left alone
    $st->zfs['maple/docs']['on'] = false;
    [, $out] = $run();
    same('cover: only the stale copy mounted there - held (not mounted), nothing uploaded', [['errors', 1, 0, ['part_unmounted maple/docs: docs']], '3'], [$errs(), $kopia('docs')], $out);
    // the click: the copy is meant to be the share now
    $st->zfs['maple/docs']['on'] = true;
    [, $out] = $run('--part-accept=ds:' . crc32('maple/docs'));
    [, $out2] = $run();
    $a = [$errs(), $kopia('docs')];
    [, $out3] = $run();
    same('cover: «that\'s intended» - what is mounted there goes up as the share, and stays so while the original lies under it', [[$ok, '3 2'], [$ok, '3 2 2']], [$a, [$errs(), $kopia('docs')]], $out . $out2 . $out3);
    // the copy unmounted: the original at its place again - the copy the notes know since the click is missing now, one click
    unset($st->zfs['hazel/docsold']['on']);
    $st->zfs['hazel/docsold']['on'] = false;
    rename("$tmp/aside/docs-3", "$mnt/maple/docs/3");
    [, $out] = $run();
    same('cover: … the stale copy taken away again - the one the run backed up last is held (one click), the original\'s yes gone', ['errors', 1, 0, ['part_unmounted hazel/docsold: docs']], $errs(), $out);
    $run('--part-accept=ds:9101');
    [, $out] = $run();
    same('cover: … the click - the original goes up whole', [$ok, '2 2 3'], [$errs(), $kopia('docs')], $out);

    // review C2: a share that is a plain folder in the pool's root dataset (hazel: also half of share two); a whole-pool copy mounted
    // at the pool's place, on top - what the pool's path shows is the copy's
    $put('hazel/loose/l1');
    $put('hazel/loose/l2');
    touch("{$f['tmp']}/boot/config/shares/loose.cfg");
    $f['settings']('', ['loose' => 'kopia']);
    [, $out] = $run();
    $a = [$errs(), $kopia('loose'), $kopia('two'), $kopia('docs')];
    $st->zfs['birch'] = ['mp' => "$mnt/hazel", 'can' => 'on', 'guid' => '9200', 'key' => '-', 'on' => true];
    [, $out] = $run();
    $h = $held();
    same('cover (review C2): a whole-pool copy mounted at the pool\'s place - the pool\'s part of its shares held (covered, the one on top named, no click), nothing of them uploaded; the others go on',
        [['errors', 1, 0, ['part_covered hazel: loose, two']], [$a[1], $a[2]], ['base:hazel', 'covered', false, 'birch', ['loose', 'two']], true],
        [$errs(), [$kopia('loose'), $kopia('two')], [$h[0]['key'] ?? null, $h[0]['why'] ?? null, $h[0]['accept'] ?? null, $h[0]['over'] ?? null, $h[0]['sources'] ?? null], $kopia('docs') !== $a[3]], $out);
    check('cover (review C2): … the log names the pool and the one on top', str_contains($out, 'Another dataset, birch, is mounted at the place of the pool hazel'), $out);
    unset($st->zfs['birch']);
    [, $out] = $run();
    same('cover (review C2): … the copy unmounted - goes on by itself', [$ok, true], [$errs(), $kopia('loose') !== $a[1]], $out);

    // review C4: a stale copy mounted over the backup place - the run ends, saying which one is on top
    $st->zfs['hazel/placeold'] = ['mp' => "$mnt/maple/UnraidSecretaryOffice", 'can' => 'on', 'guid' => '9250', 'key' => '-', 'on' => true];
    [$code, $out] = $run();
    $s = $status();
    same('cover (review C4): a dataset over the backup place - the run ends before anything is written, its own reason with the one on top',
        [1, 'place_part_covered', ['share' => 'UnraidSecretaryOffice', 'part' => 'maple/UnraidSecretaryOffice', 'over' => 'hazel/placeold']],
        [$code, $s['message_code'] ?? $s['message'] ?? null, $s['message_params'] ?? null], $out);
    unset($st->zfs['hazel/placeold']);
    [, $out] = $run();
    same('cover (review C4): … unmounted - on again', $ok, $errs(), $out);
    $st->zfs['birch'] = ['mp' => "$mnt/maple", 'can' => 'on', 'guid' => '9200', 'key' => '-', 'on' => true];
    [$code, $out] = $run();
    $s = $status();
    same('cover (review C4): … a whole-pool copy over the place\'s pool - the same', [1, 'place_part_covered', ['share' => 'UnraidSecretaryOffice', 'part' => 'maple', 'over' => 'birch']],
        [$code, $s['message_code'] ?? $s['message'] ?? null, $s['message_params'] ?? null], $out);
    unset($st->zfs['birch']);
    [, $out] = $run();
    same('cover (review C4): … unmounted - on again', $ok, $errs(), $out);

    // review C3: the notes lost (an update from 1.99.3 or older); a child not mounted that night is held and noted only so (held);
    // later mounted again with a stale copy on top - held as covered, never the copy taken for the share
    unlink("$data/state/parts.json");
    $f['lock']('maple/kids/secret', 'unmounted');
    [, $out] = $run();
    $g = (string) crc32('maple/kids/secret');
    $a = [$errs(), $notes()['ds'][$g]['held'] ?? null];
    $f['unlock']('maple/kids/secret');
    $st->zfs['hazel/secretold'] = ['mp' => "$mnt/maple/kids/secret", 'can' => 'on', 'guid' => '9300', 'key' => '-', 'on' => true];
    $k = $kopia('kids');
    [, $o1] = $run();
    $b = [$errs(), $kopia('kids'), isset($notes()['ds']['9300'])];
    [, $o2] = $run();
    same('cover (review C3): noted only while held, then mounted under a stale copy - held (covered) both nights, the copy never noted, nothing uploaded',
        [[['errors', 1, 0, ['part_unmounted maple/kids/secret: kids']], true], [['errors', 1, 0, ['part_covered maple/kids/secret: kids']], $k, false], ['errors', 1, 0, ['part_covered maple/kids/secret: kids']]],
        [$a, $b, $errs()], $out . $o1 . $o2);
    unset($st->zfs['hazel/secretold']);
    [, $out] = $run();
    same('cover (review C3): … the copy unmounted - on again', $ok, $errs(), $out);

    // second review: a new pool of the same name (another root guid, the files there); the old one imported beside it but not
    // mounted (zpool import -N), its root's mount point still the pool's place - nothing covers anything: as any other pool of the
    // same name with the files there, the run goes on (the place lies on it too)
    $st->zfs['maple']['guid'] = '9400';
    $st->zfs['maple_old'] = ['mp' => "$mnt/maple", 'can' => 'on', 'guid' => (string) crc32('maple'), 'key' => '-', 'on' => false];
    [$code, $out] = $run();
    same('cover (second review): the old pool imported, not mounted, beside a new one of the same name - nothing covered, the run goes on',
        [0, $ok, []], [$code, $errs(), $held()], $out);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A VM set to «off» (the third review of 1.99.4: B1). Its own dataset is the pool's root when domains is a plain folder there: nothing
 *  else of the pool goes with it. What lies inside its dataset is as in 1.99.3: a local snapshot, a warning, the share goes up - and
 *  never held, mounted or not */
function testPartsVmOff(): void
{
    if (posix_getuid() !== 0) {
        check('parts vm off: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('vmoff');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'fake' => $fake, 'st' => $st, 'kopia' => $kopia, 'snaps' => $snaps, 'put' => $put, 'held' => $held] = $f;
    $ok = ['ok', 0, 0, []];
    $ds = fn (string $n, string $mp = '') => $st->zfs[$n] = ['mp' => "$mnt/" . ($mp ?: $n), 'can' => 'on', 'guid' => (string) crc32($n), 'key' => '-', 'on' => true];
    $own = 'source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; load_settings >/dev/null 2>&1; inv_scan; vm_load; for v in "${VM_NAMES[@]}"; do echo "$v=${VM_OWN_DS[$v]}"; done';
    $last = fn (string $s) => array_slice(explode(' ', $kopia($s)), -1)[0];
    partsMountAsZfs($f['tmp']);

    // domains: a plain folder in the pool's root dataset, one VM in it
    unset($st->zfs['maple/domains']);
    $put('maple/domains/Win/vdisk1.img');
    $ds('maple/appdata/notes');
    $put('maple/appdata/notes/f');
    $put('maple/appdata/notes/g');
    partsVms($f, ['Win' => 'domains/Win/vdisk1.img']);
    $items = "[app \"notes\"]\nkopia = yes\nfolder = appdata/notes\n";
    $f['settings']($items . "[vm \"Win\"]\nmode = snapshot\nprepare = none\n");
    [, $out] = $run();
    $sets = ['maple', 'maple/appdata', 'maple/appdata/notes', 'maple/appdata/pg', 'maple/kids/secret'];
    $n = array_map($snaps, $sets);
    $k = array_map($last, ['.apps_notes', 'appdata', 'kids']);
    $a = $errs();
    $f['settings']($items . "[vm \"Win\"]\nmode = off\n");
    [, $o1] = $run();
    [, $o2] = runEnv(['bash', '-c', $own], $f['env'], 60);
    $run();
    same('vm off: in a plain folder of the pool\'s root dataset, so that is its «own» - every dataset of the pool still has its snapshot each night, the share and the app all their files',
        [$ok, $ok, 'Win=maple', [1, 1, 1, 1, 1], [3, 3, 3, 3, 3], $k, '2'], [$a, $errs(), trim($o2), $n, array_map($snaps, $sets), array_map($last, ['.apps_notes', 'appdata', 'kids']), $k[0]], $out . $o1);

    // a dataset of its own, one inside by its name and one by where it is mounted
    exec('rm -rf ' . escapeshellarg("$mnt/maple/domains/Win"));
    foreach (['maple/domains' => '', 'maple/domains/Off' => '', 'maple/domains/Off/in' => '', 'maple/invm' => 'maple/domains/Off/invm'] as $n => $mp) {
        $ds($n, $mp);
        $put(($mp ?: $n) . '/v');
    }
    partsVms($f, ['Off' => 'domains/Off/v']);
    $f['settings']($items . "[vm \"Off\"]\nmode = off\n", ['domains' => 'kopia']);
    $in = ['maple/domains', 'maple/domains/Off', 'maple/domains/Off/in', 'maple/invm'];
    $b = array_map($snaps, $in);
    [, $out] = $run();
    $up = fn () => count(explode(' ', $kopia('domains')));
    [, $o2] = runEnv(['bash', '-c', $own], $f['env'], 60);
    same('vm off: what lies inside its own dataset keeps its local snapshot, two warnings say that it goes no further; the share goes up, nothing is held',
        [['warnings', 0, 2, []], 'Off=maple/domains/Off', [0, 0, 0, 0], [1, 0, 1, 1], 1, [], 2],
        [$errs(), trim($o2), $b, array_map($snaps, $in), $up(), $held(), substr_count($out, 'only in its local snapshot - it lies inside')], $out);
    $f['lock']('maple/invm', 'unmounted');
    $f['lock']('maple/domains/Off/in', 'locked');
    [, $out] = $run();
    $a = [$errs(), $up(), $held()];
    $f['lock']('maple/domains/Off');
    [, $o1] = $run();
    same('vm off: … these not mounted, then its own locked too - nobody waits for them, the share goes up both nights', [[$ok, 2, []], [$ok, 3, []], [3, 0, 1, 1]], [$a, [$errs(), $up(), $held()], array_map($snaps, $in)], $out . $o1);
    same('vm off: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** A dataset that isn't mounted while another one is at its mount point (the third review of 1.99.4: B2): a copy of the whole pool made
 *  with zfs send -R keeps the original's mount points. Nothing is missing there - but once the original isn't there either, it is */
function testPartsTaken(): void
{
    if (posix_getuid() !== 0) {
        check('parts taken: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('taken');
    partsMountAsZfs($f['tmp']);
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'fake' => $fake, 'st' => $st, 'kopia' => $kopia, 'snaps' => $snaps, 'put' => $put, 'held' => $held, 'notes' => $notes, 'data' => $data] = $f;
    $ok = ['ok', 0, 0, []];
    $run();
    $run();
    // the copy on a third pool, with the engine's snapshots of before; the first night after the update: no notes
    mkdir("$mnt/birch", 0700);
    touch("{$f['tmp']}/boot/config/pools/birch.cfg");
    $st->zfs['birch'] = ['mp' => "$mnt/birch", 'can' => 'on', 'guid' => '5000', 'key' => '-', 'on' => true];
    $of = ['', '/docs', '/kids', '/kids/secret', '/two', '/appdata', '/appdata/pg', '/UnraidSecretaryOffice'];
    foreach ($of as $i => $n) {
        $st->zfs["birch/copy$n"] = ['mp' => "$mnt/maple$n", 'can' => 'noauto', 'guid' => (string) (5001 + $i), 'key' => '-', 'on' => false];
        for ($d = 1; $d <= 5; $d++) {        // more than the retention (3) keeps
            file_put_contents("$fake/snaps.txt", "birch/copy$n@uso-backup-2026110$d-0300\n", FILE_APPEND);
        }
    }
    $docs = '5002';
    $five = fn () => array_values(array_unique(array_map(fn ($n) => $snaps("birch/copy$n"), $of)));
    unlink("$data/state/parts.json");
    $n = $snaps('maple/docs');
    [, $out] = $run();
    same('taken: an unmounted copy of the whole pool, its mount points those of the original - everything is backed up as ever, nothing held, the copy never noted as a part',
        [$ok, $n + 1, '3 3 3', '3 3 3', [], []],
        [$errs(), $snaps('maple/docs'), $kopia('docs'), $kopia('kids'), $held(), array_values(array_filter(array_keys($notes()['ds'] ?? []), fn ($g) => (int) $g >= 5000 && (int) $g <= 5100))], $out);
    // the same as zfs recv -u leaves it: canmount=on, not mounted until the next restart; one with a blank in its name
    $st->zfs['maple/kids/my pics'] = ['mp' => "$mnt/maple/kids/my pics", 'can' => 'on', 'guid' => '6001', 'key' => '-', 'on' => true];
    $put('maple/kids/my pics/p1');
    $st->zfs['birch/copy/kids/my pics'] = ['mp' => "$mnt/maple/kids/my pics", 'can' => 'on', 'guid' => '6002', 'key' => '-', 'on' => false];
    foreach ($of as $n) {
        $st->zfs["birch/copy$n"]['can'] = 'on';
    }
    [, $out] = $run();
    $a = $errs();
    [, $o1] = $run();
    same('taken: the same copy with canmount=on - never a dataset of the share: both nights everything goes up; its snapshots neither grow nor go; the original\'s own, also one with a blank, are as ever',
        [$ok, $ok, '3 4 4', [5], 0, 2, 3], [$a, $errs(), $kopia('kids'), $five(), $snaps('birch/copy/kids/my pics'), $snaps('maple/kids/my pics'), $snaps('maple/kids/secret')], $out . $o1);
    unset($st->zfs['maple/kids/my pics'], $st->zfs['birch/copy/kids/my pics']);
    exec('rm -rf ' . escapeshellarg("$mnt/maple/kids/my pics"));
    // something lies on top of the original
    $newest = fn (string $ds) => array_slice(array_values(preg_grep('/^' . preg_quote($ds, '/') . '@/', file("$fake/snaps.txt", FILE_IGNORE_NEW_LINES))), -1)[0] ?? '';
    $st->mounts = "tmpfs $mnt/maple/kids/secret tmpfs rw 0 0\n";
    [, $out, $ts] = $run();
    same('taken: a tmpfs on top of the mounted original - still the share\'s: its snapshot, its files; the copy below is nothing to wait for', [$ok, "maple/kids/secret@uso-backup-$ts", '4 4 3'], [$errs(), $newest('maple/kids/secret'), $kopia('kids')], $out);
    unset($st->mounts);
    // both mounted at the same place (after a restart), in either order: as in 1.99.3 one goes up, a warning names the other
    $zfs = $st->zfs;
    $both = [];
    foreach ([false, true] as $first) {
        $c = ['birch/copy/kids/secret' => ['on' => true] + $zfs['birch/copy/kids/secret']];
        $st->zfs = $first ? $c + $zfs : array_diff_key($zfs, $c) + $c;
        [, $out, $ts] = $run();
        $both[] = [$errs(), substr($kopia('kids'), -1), $newest('maple/kids/secret') === "maple/kids/secret@uso-backup-$ts", substr_count($out, 'could not be mounted')];
    }
    // 1.99.6 (audit engine-parts F1): the copy on top - what shows there isn't the original's content: held (covered); the original on top - as before
    same('taken: the copy and the original both mounted there - the copy on top: held, the original\'s snapshot taken, nothing uploaded; the original on top: it goes up, a warning names the other',
        [[['errors', 1, 0, ['part_covered maple/kids/secret: kids']], '3', true, 0], [['warnings', 0, 1, []], '3', true, 1]], $both, $out);
    $st->zfs = $zfs;
    $run();
    // a folder of another dataset bound over the place of a locked one: that is not the dataset
    $f['lock']('maple/kids/secret');
    $st->mounts = "maple/docs $mnt/maple/kids/secret zfs rw 0 0\n";
    [, $out] = $run();
    same('taken: a bind at the place of a locked dataset doesn\'t stand for it - held', ['part_locked maple/kids/secret: kids', 'part_unmounted birch/copy/kids/secret: kids'], $errs()[3], $out);
    unset($st->mounts);
    $f['unlock']('maple/kids/secret');
    foreach ($of as $n) {
        $st->zfs["birch/copy$n"]['can'] = 'noauto';
    }
    $run();
    // the original locked: the copy at the same mount point doesn't stand for it
    $f['lock']('maple/docs');
    $run();
    [, $out] = $run();
    $a = [$errs(), $kopia('docs')];
    $noted = isset($notes()['ds'][$docs]);
    $f['unlock']('maple/docs');
    [, $o1] = $run();
    same('taken: … the original locked - held, both nights; unlocked it goes on without a click, and the copy is nothing to wait for again',
        [[['errors', 2, 0, ['part_locked maple/docs: docs', 'part_unmounted birch/copy/docs: docs']], '3 3 3'], true, $ok, false], [$a, $noted, $errs(), isset($notes()['ds'][$docs])], $out . $o1);
    same('taken: the log names the click for both', 2, preg_match_all('/^.*ERROR.*(?:maple|birch\/copy)\/docs is (?:locked|not mounted).*Is it a copy or not needed\? Click «That\'s intended…» on Mr\. Backupsy\'s page\.$/m', $out), $out);
    // noted on such a night, then the copy's pool is taken out, the original is back
    $f['lock']('maple/docs');
    $run();
    $f['unlock']('maple/docs');
    $f['away']('birch');
    [, $out] = $run();
    $a = $errs();
    [, $o1] = $run();
    same('taken: noted on such a night, then the copy\'s pool is taken out - nothing is missing while the original is mounted', [$ok, $ok, []], [$a, $errs(), $held()], $out . $o1);
    $f['back']('birch');
    // something else than ZFS mounted at the place of a locked share: its content isn't there, so held - and after the click what is there goes up
    $f['lock']('maple/docs');
    $put('maple/docs/t1');
    $st->mounts = "tmpfs $mnt/maple/docs tmpfs rw 0 0\n";
    [, $out] = $run();
    $a = [$errs()[3], $kopia('docs')];
    foreach (array_column($held(), 'key') as $k) {
        $run("--part-accept=$k");
    }
    [, $o1] = $run();
    same('taken: a tmpfs at the place of a locked share - held; after the click the share is what is mounted there, not nothing',
        [[['part_locked maple/docs: docs', 'part_unmounted birch/copy/docs: docs'], '3 3 3'], '3 3 1', []], [$a, $kopia('docs'), $held()], $out . $o1);
    unset($st->mounts);
    $f['unlock']('maple/docs');
    $run();
    // the backup place's own: there is no click, so none is named
    $f['lock']('maple/UnraidSecretaryOffice');
    unset($st->zfs['birch/copy/UnraidSecretaryOffice']);
    [, $out] = $run();
    same('taken: the backup place itself locked - no click, the log names none', [[false], 1, 0], [array_column($held(), 'accept'), substr_count($out, 'maple/UnraidSecretaryOffice is locked'), substr_count($out, 'Is it a copy')], $out);
    same('taken: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($f['tmp']));

    // a first set-up: the engine's data folder on a pool that has such a copy
    $f = partsFixture('takendata', ['data' => 'maple/appdata/office/unraid-backup']);
    $f['st']->zfs['hazel/copy'] = ['mp' => "{$f['mnt']}/maple/appdata", 'can' => 'noauto', 'guid' => '5001', 'key' => '-', 'on' => false];
    unlink("{$f['data']}/settings.ini");
    $dirs = 'source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . ' >/dev/null 2>&1; ub_data_dirs >/dev/null 2>&1; echo "rc=$? ${PART_BELOW:-}"';
    $f['write']();
    [, $a] = runEnv(['bash', '-c', $dirs], $f['env'], 30);
    $f['lock']('maple/appdata');
    $f['write']();
    [, $b] = runEnv(['bash', '-c', $dirs], $f['env'], 30);
    same('taken: the data folder of a first set-up - free while the original is mounted, refused once it is locked', ['rc=0', 'rc=1'], [trim($a), substr($b, 0, 4)], $a . $b);
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** «That's intended…» for a share's own dataset while files lie in the plain folder at its place: from the click on that folder is the share,
 *  as in 1.99.3. Up to then it was in no plan any more, and the run said ok. A folder without a file stays no place of the share */
function testPartsInstead(): void
{
    if (posix_getuid() !== 0) {
        check('parts instead: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('instead');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'fake' => $fake, 'kopia' => $kopia, 'snaps' => $snaps, 'put' => $put, 'held' => $held, 'notes' => $notes] = $f;
    $f['settings']("[app \"pg\"]\nkopia = yes\nfolder = docs/a\n");
    $ok = ['ok', 0, 0, []];
    $yes = function () use ($run, $held): void {
        foreach (array_column($held(), 'key') as $k) {
            $run("--part-accept=$k");
        }
    };
    $acc = fn () => array_keys($notes()['accepted'] ?? []);
    $at = fn (string $ds) => isset($notes()['ds'][(string) crc32($ds)]);
    for ($i = 0; $i < 3; $i++) {
        [, $out] = $run();
    }
    $app = $kopia('.apps_pg');
    $one = (int) substr($app, -1);        // the app's one file in the share, and its package
    $n = $snaps('maple/docs');
    foreach (['locked', 'unmounted'] as $why) {
        $key = 'ds:' . crc32('maple/docs');
        $top = $snaps('maple');        // the dataset the plain folder lies in
        $f['lock']('maple/docs', $why);
        $put('maple/docs/p1');
        $put('maple/docs/.hidden');
        $put('maple/docs/a/q1');
        $put('maple/docs/a/q2');
        $run();
        [, $out] = $run();
        same("instead $why: before the click - held, nothing goes up, nothing is thinned, the folder is no place of the share", [['errors', 1, 0, ["part_$why maple/docs: docs, pg"]], '3 3 3', $app, $n, $top],
            [$errs(), $kopia('docs'), $kopia('.apps_pg'), $snaps('maple/docs'), $snaps('maple')], $out);
        $yes();
        [, $out] = $run();
        $a = $errs();
        $put('maple/docs/p2');
        $put('maple/docs/a/q3');
        [, $o1] = $run();
        same("instead $why: after it - what lies there goes up, each night what is new, the app's own source too; the dataset's snapshots stay, the yes stays",
            [$ok, $ok, '3 4 6', "$one " . ($one + 1) . ' ' . ($one + 2), $n, [$key], true, []], [$a, $errs(), $kopia('docs'), $kopia('.apps_pg'), $snaps('maple/docs'), $acc(), $at('maple/docs'), $held()], $out . $o1);
        $f['unlock']('maple/docs');
        [, $out] = $run();
        same("instead $why: mounted again - the share is the dataset again, no yes left over", [$ok, '4 6 3', "$one", [], true], [$errs(), $kopia('docs'), substr($kopia('.apps_pg'), -1), $acc(), $at('maple/docs')], $out);
        $run();
        $run();
        $n = $snaps('maple/docs');
        $app = $kopia('.apps_pg');
    }
    // a folder without a file: as before the share has no place there, its states stay
    $f['lock']('maple/docs');
    mkdir("$mnt/maple/docs/a", 0700);
    $run();
    $yes();
    $run();
    [, $out] = $run();
    $a = [$errs()[1], $kopia('docs'), $acc()];
    // nobody knows (too slow to say, an error): it counts as files
    file_put_contents("$fake/slow", "$mnt/maple/docs");
    $put('maple/docs/a/deep');
    [, $o1] = $run();
    unlink("$fake/slow");
    same('instead: only an empty folder there - nothing goes up, the earlier states stay; not known whether there is a file - it goes up', [[0, '3 3 3', ['ds:' . crc32('maple/docs')]], '3 3 1'], [$a, $kopia('docs')], $out . $o1);
    $f['unlock']('maple/docs');
    // a share on two pools: the plain folder and the other pool's part
    $f['lock']('maple/two');
    $put('maple/two/p1');
    $put('maple/two/p2');
    $run();
    $yes();
    [, $out] = $run();
    same('instead: a share on two pools - both parts go up', [$ok, '3 3 4'], [$errs(), $kopia('two')], $out);
    same('instead: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($f['tmp']));

    // a pool that sleeps is asked only by a run that wakes it anyway
    foreach (['wake' => true, 'skip' => false] as $mode => $asked) {
        $f = partsFixture("instead$mode", ['general' => "asleep_pools = $mode\n"]);
        $f['run']();
        $f['run']();
        $f['lock']('hazel/two');
        $f['put']('hazel/two/p1');
        $f['run']();
        $f['run']('--part-accept=ds:' . crc32('hazel/two'));
        $f['st']->sleep['hazel'] = 1;
        $looks = fn (array $l) => count(array_filter($l, fn (string $x) => str_contains($x, 'parts_instead')));
        [$l, $out] = $f['traced']('hazel/two', '--check');
        $a = $looks($l);
        [$l, $o1] = $f['traced']('hazel/two');
        $b = $looks($l) > 0;
        same("instead $mode: the pool sleeps - never asked by the check, by the run only if it may wake it", [0, $asked], [$a, $b], $out . $o1);
        exec('rm -rf ' . escapeshellarg($f['tmp']));
    }
}

/** Shares that are plain folders in the root dataset of the same pool (1.99.5): that dataset's snapshot is mounted once and serves them all.
 *  Up to 2.87 only the first went offsite, the others, and every app in them, failed each night. Nothing is missing here */
function testPartsRoot(): void
{
    if (posix_getuid() !== 0) {
        check('parts root: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('root');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'fake' => $fake, 'st' => $st, 'kopia' => $kopia, 'snaps' => $snaps, 'put' => $put, 'tmp' => $tmp] = $f;
    partsMountAsZfs($tmp);
    // docs, kids, «my pics»: plain folders in maple; two, more: one in maple and one in hazel; appdata, domains and the place: datasets
    foreach (['maple/docs', 'maple/kids', 'maple/kids/secret', 'maple/two', 'hazel/two'] as $n) {
        unset($st->zfs[$n]);
    }
    foreach (['maple/my pics/1', 'maple/kids/notes/n1', 'maple/kids/notes/n2', 'maple/more/m', 'hazel/more/h1', 'hazel/more/h2', 'hazel/more/h3'] as $n) {
        $put($n);
    }
    foreach (['my pics', 'more'] as $n) {
        touch("$tmp/boot/config/shares/$n.cfg");
    }
    $app = "[app \"notes\"]\nkopia = yes\nfolder = kids/notes\n";
    $f['settings']($app, ['my pics' => 'kopia', 'more' => 'kopia']);
    $left = fn () => array_values(preg_grep('# (?:' . preg_quote("$mnt/addons", '#') . '|' . preg_quote("$tmp/stage", '#') . ')/#', file("$fake/mounts", FILE_IGNORE_NEW_LINES)));
    $srcs = ['docs', 'kids', 'my pics', 'two', 'more', '.apps_notes', 'appdata'];
    [, $out] = $run();
    file_put_contents("$fake/upload", 'cat "$FAKE/mounts" >"$FAKE/during"');
    [, $o1] = $run();
    $layers = preg_grep('# ' . preg_quote("$tmp/stage/layers", '#') . '/#', file("$fake/during", FILE_IGNORE_NEW_LINES) ?: []);
    $want = [['ok', 0, 0, []], ['3 3', '5 5', '1 1', '3 3', '4 4', '2 2', '6 6'], [2, 2], 2, []];
    same('root: three shares in the pool\'s root dataset, two more with a part in each of two pools\' roots, an app with a source of its own in the second, one with a dataset beside them - all whole, both nights; each root mounted once, nothing left mounted',
        $want, [$errs(), array_map($kopia, $srcs), [$snaps('maple'), $snaps('hazel')], count($layers), $left()], $out . $o1);
    // ended by a signal during an upload
    file_put_contents("$fake/upload", 'p=$PPID; t=""; while [[ "$p" -gt 1 ]]; do grep -aq backup.sh "/proc/$p/cmdline" && t="$p"; p="$(awk \'{ print $4 }\' "/proc/$p/stat")"; done; cat "$FAKE/mounts" >"$FAKE/during"; kill -TERM "$t"; sleep 3');
    [$code, $out] = $run();
    $during = count(preg_grep('#@uso-backup-\S+ ' . preg_quote("$tmp/stage/layers", '#') . '/#', file("$fake/during", FILE_IGNORE_NEW_LINES) ?: []));
    unlink("$fake/upload");
    $a = [$code, ($f['status']())['result'] ?? null, $during, $left()];
    [, $o1] = $run();
    same('root: ended by a signal while Kopia uploads - both roots were mounted, nothing stays mounted, and the next night is whole', [[143, 'aborted', 2, []], ['ok', 0, 0, []], '3', []], [$a, $errs(), substr($kopia('my pics') . $kopia('docs'), -1), $left()], $out . $o1);
    // two datasets whose names differ only in where the slash is: each share has its own files
    foreach (['maple_a', 'maple_a/b', 'hazel/b', 'maple/a_b', 'hazel/a_b'] as $n) {
        $st->zfs[$n] = ['mp' => "$mnt/$n", 'can' => 'on', 'guid' => (string) crc32($n), 'key' => '-', 'on' => true];
    }
    touch("$tmp/boot/config/pools/maple_a.cfg");
    foreach (['maple_a/b/1', 'maple_a/b/2', 'hazel/b/3', 'maple/a_b/1', 'hazel/a_b/2', 'hazel/a_b/3', 'hazel/a_b/4', 'hazel/a_b/5'] as $n) {
        $put($n);
    }
    foreach (['b', 'a_b'] as $n) {
        touch("$tmp/boot/config/shares/$n.cfg");
    }
    $f['settings']($app, ['my pics' => 'kopia', 'more' => 'kopia', 'b' => 'kopia', 'a_b' => 'kopia']);
    [, $out] = $run();
    same('root: the datasets maple_a/b and maple/a_b of two shares - each with its own files', [['ok', 0, 0, []], '3', '5', []], [$errs(), $kopia('b'), $kopia('a_b'), $left()], $out);
    same('root: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The engine's snapshots on copies that stay unmounted and are filled by zfs send after every run (README «A part that isn't there»): none goes
 *  from one with a mount point below /mnt, though its original is well and has let them go; one without such a place has the general retention */
function testPartsCopyStays(): void
{
    if (posix_getuid() !== 0) {
        check('parts copy stays: backup.sh runs as root only — not run here', true);
        return;
    }
    // the general retention keeps 2, the original's own 4
    $f = partsFixture('copystays', ['retention' => '2 0 0', 'shares' => ['docs' => "kopia\nretention = 4 0 0", 'store' => 'off']]);
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'fake' => $fake, 'st' => $st, 'tmp' => $tmp, 'data' => $data] = $f;
    @mkdir("$mnt/hazel/store", 0700);
    touch("$tmp/boot/config/shares/store.cfg");
    // in a share of the user's for his copies, unmounted and locked; at the original's own mount point — and three without a place below /mnt that could be mounted
    $copies = ['hazel/store/docs' => ["$mnt/hazel/store/docs", 'noauto', '-'], 'hazel/store/locked' => ["$mnt/hazel/store/locked", 'on', 'unavailable'], 'hazel/whole' => ["$mnt/maple/docs", 'noauto', '-'],
               'hazel/none' => ['none', 'on', '-'], 'hazel/legacy' => ['legacy', 'on', '-'], 'hazel/off' => ["$mnt/hazel/off", 'off', '-']];
    foreach ($copies as $n => [$mp, $can, $key]) {
        $st->zfs[$n] = ['mp' => $mp, 'can' => $can, 'guid' => (string) crc32($n), 'key' => $key, 'on' => false];
    }
    $of = fn (string $ds) => array_values(array_map(fn ($l) => explode('@', $l)[1], preg_grep('/^' . preg_quote($ds, '/') . '@/', file("$fake/snaps.txt", FILE_IGNORE_NEW_LINES))));
    $out = '';
    $all = [];
    for ($i = 0; $i < 8; $i++) {
        [, $out] = $run();
        $s = $of('maple/docs');
        $all[] = $s = end($s);
        $guid = trim((string) shell_exec('cksum <<<' . escapeshellarg("maple/docs@$s") . " | cut -d' ' -f1"));
        foreach (array_keys($copies) as $c) {        // zfs send -i: the run's snapshot with its guid
            file_put_contents("$fake/snaps.txt", "$c@$s\n", FILE_APPEND);
            file_put_contents("$fake/snapguid", "$c@$s\t$guid\n", FILE_APPEND);
        }
    }
    $last = array_slice($all, -3);      // the two the general retention keeps, and the one sent since
    same('copy stays: eight nights - an unmounted copy with a mount point below /mnt keeps all eight, one with none, legacy or canmount=off what the general retention keeps; the original its own',
        [['ok', 0, 0, []], [$all, $all, $all, $last, $last, $last], array_slice($all, -4)], [$errs(), array_map($of, array_keys($copies)), $of('maple/docs')], $out);
    $gone = array_merge(...array_column(json_decode((string) file_get_contents("$data/state/pruned.json"), true)['runs'], 'zfs'));
    same('copy stays: … and none of theirs is in the list of what the retention removed', [], array_values(preg_grep('#^hazel/(store/|whole@)#', $gone)));
    same('copy stays: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** 2.87.3 (audit 1990, engine-parts F2): one rule for «was something there?» - a dataset counts as a part of its share only when it
 *  held a file of the share at the last good run, like a pool or disk. One that was empty and is away now is a warning, never a
 *  hold (up to 2.87.2 every dataset mounted in a share was noted, and an empty one away held the whole share) */
function testPartsEmpty(): void
{
    if (posix_getuid() !== 0) {
        check('parts empty: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('empty');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'st' => $st, 'kopia' => $kopia, 'notes' => $notes, 'held' => $held, 'put' => $put] = $f;
    $ok = ['ok', 0, 0, []];
    $g = (string) crc32('maple/appdata/empty');
    mkdir("$mnt/maple/appdata/empty", 0700);
    $st->zfs['maple/appdata/empty'] = ['mp' => "$mnt/maple/appdata/empty", 'can' => 'on', 'guid' => $g, 'key' => '-', 'on' => true];
    $run();
    [, $out] = $run();
    $n = $notes()['ds'] ?? [];
    same('empty: a dataset without a file in a share - noted as empty; one with files (pg) as ever', [$ok, true, null], [$errs(), $n[$g]['empty'] ?? null, $n[(string) crc32('maple/appdata/pg')]['empty'] ?? null], $out);
    $k = $kopia('appdata');
    $f['lock']('maple/appdata/empty', 'unmounted');
    [$code, $out] = $run();
    $a = [$code, $errs(), $held(), $kopia('appdata') !== $k, $notes()['ds'][$g]['empty'] ?? null];
    [, $o1] = $run();
    same('empty: … not mounted - a warning naming it and its share, never a hold: appdata goes up both nights, the note stays «empty»',
        [[0, ['warnings', 0, 1, ['part_empty_away maple/appdata/empty: appdata']], [], true, true], ['warnings', 0, 1, ['part_empty_away maple/appdata/empty: appdata']]], [$a, $errs()], $out . $o1);
    check('empty: … the log says why it isn\'t held', str_contains($out, 'at the last backup it held no file of appdata'), $out);
    $f['lock']('maple/appdata/empty', 'locked');
    [, $out] = $run();
    same('empty: … locked - the same warning', ['warnings', 0, 1, ['part_empty_away maple/appdata/empty: appdata']], $errs(), $out);
    // filled once and backed up: a part like any other
    $f['unlock']('maple/appdata/empty');
    $put('maple/appdata/empty/f1');
    [, $out] = $run();
    $a = [$errs(), $notes()['ds'][$g]['empty'] ?? null];
    $f['lock']('maple/appdata/empty', 'unmounted');
    [, $o1] = $run();
    same('empty: … a file put in, a run - noted with files; not mounted again - held', [[$ok, null], ['errors', 1, 0, ['part_unmounted maple/appdata/empty: appdata']]], [$a, $errs()], $out . $o1);
    // emptied by its user, a run sees it so: the same rule as a pool emptied by the mover
    $f['unlock']('maple/appdata/empty');
    unlink("$mnt/maple/appdata/empty/f1");
    [, $out] = $run();
    $a = [$errs(), $notes()['ds'][$g]['empty'] ?? null];
    $f['lock']('maple/appdata/empty', 'unmounted');
    [, $o1] = $run();
    same('empty: … emptied and seen so by a run - empty again; then away: a warning', [[$ok, true], ['warnings', 0, 1, ['part_empty_away maple/appdata/empty: appdata']]], [$a, $errs()], $out . $o1);
    same('empty: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}

/** 2.87.3 (audit 1990, engine-parts F3): «that's intended…» for a dataset is kept while the dataset is there and not mounted at its place
 *  - also while the one above it is away too - or while its pool isn't imported; it goes only once a run sees it mounted, or destroyed
 *  while its pool is imported. Up to 2.87.2 such a night dropped it, and the same question came again (now every copy costs a click) */
function testPartsYesKept(): void
{
    if (posix_getuid() !== 0) {
        check('parts yes kept: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('yeskept');
    ['run' => $run, 'errs' => $errs, 'mnt' => $mnt, 'st' => $st, 'notes' => $notes, 'put' => $put] = $f;
    $ok = ['ok', 0, 0, []];
    $acc = fn () => array_keys($notes()['accepted'] ?? []);
    $run();
    $run();
    // nested: the child accepted, then its parent away for a night
    $g = 'ds:' . crc32('maple/kids/secret');
    $f['lock']('maple/kids/secret');
    $run();
    $run("--part-accept=$g");
    [, $out] = $run();
    $a = [$errs(), $acc()];
    $f['lock']('maple/kids', 'unmounted');
    [, $o1] = $run();
    $b = [$errs(), $acc()];
    $f['unlock']('maple/kids');
    [, $o2] = $run();
    same('yes kept: a child accepted, its parent not mounted for a night (held) - the child\'s yes stays; the parent back, no new click',
        [[$ok, [$g]], [['errors', 1, 0, ['part_unmounted maple/kids: kids']], [$g]], [$ok, [$g]]], [$a, $b, [$errs(), $acc()]], $out . $o1 . $o2);
    $f['unlock']('maple/kids/secret');
    [, $out] = $run();
    same('yes kept: … the child mounted again - its yes goes', [$ok, []], [$errs(), $acc()], $out);
    // a dataset of another pool mounted into a share, locked and accepted; its pool not imported for a night
    $st->zfs['birch'] = ['mp' => 'none', 'can' => 'on', 'guid' => '7000', 'key' => '-', 'on' => false];
    $st->zfs['birch/vault'] = ['mp' => "$mnt/maple/docs/vault", 'can' => 'on', 'guid' => '7001', 'key' => '-', 'on' => true];
    $put('maple/docs/vault/v1');
    $run();
    $f['lock']('birch/vault');
    $run();
    $run('--part-accept=ds:7001');
    [, $out] = $run();
    $a = [$errs(), $acc()];
    $st->gone['birch'] = 1;
    [, $o1] = $run();
    $b = [$errs(), $acc()];
    unset($st->gone['birch']);
    [, $o2] = $run();
    same('yes kept: a dataset of another pool, accepted - its pool not imported for a night: the yes stays; imported again, still locked: no new click',
        [[$ok, ['ds:7001']], [$ok, ['ds:7001']], [$ok, ['ds:7001']]], [$a, $b, [$errs(), $acc()]], $out . $o1 . $o2);
    unset($st->zfs['birch/vault']);
    [, $out] = $run();
    same('yes kept: … destroyed while its pool is imported - the yes goes', [$ok, []], [$errs(), $acc()], $out);
    same('yes kept: the tests\' clock knew every date call', '', testsClockUnsupported($f['clock']));
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}
