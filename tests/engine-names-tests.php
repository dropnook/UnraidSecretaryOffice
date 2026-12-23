<?php
declare(strict_types=1);

/*
 * Names, numbers and markers that come from elsewhere - a share's or a VM's name, settings.ini, a note, a USB disk's marker and records, a
 * restored package - are checked when they are read, before bash looks something up or calculates with them (engine 2.99.11). The only
 * command in here is `touch hit`, in the test's own folder. Required by tests/run.php; its part is `enginenames`.
 */

/** Names a share or a VM may have, and some nobody gives: each is only ever a name */
const ENGINE_NAMES = ['plain', 'a b', "it's", 'q"q', 'a[b', 'a]b', ']', '[', 'x[0]', 'Büro ä', '$HOME', '$x', 'a`b', 'a\\b', '\\', '*', '@', '-1', '0', ' ', '#', '~', '$(touch hit)', '`touch hit`', 'q[$(touch hit)]'];

/** The engine's shell scripts and the plugin's: path => lines, comment lines emptied */
function engineShellLines(): array
{
    $out = [];
    foreach (['backup/*.sh', 'backup/lib/*.sh', 'plugin/scripts/*.sh', 'plugin/event/*', 'smartmover/*.sh', 'gather/*.sh'] as $g) {
        foreach (glob(OFFICE_DIR . "/$g") ?: [] as $f) {
            $out[substr($f, strlen(OFFICE_DIR) + 1)] = preg_replace('/^\s*#.*$/', '', file($f, FILE_IGNORE_NEW_LINES) ?: []);
        }
    }
    return $out;
}

/** Every place of the engine that drops an entry by its name, run as it stands there with awkward names: that entry goes, nothing else does */
function testEngineNamesDropped(): void
{
    $tmp = usbFilesTmp('names');
    $drops = [];
    foreach (engineShellLines() as $f => $lines) {
        foreach (str_starts_with($f, 'backup/') ? $lines : [] as $l) {
            if (preg_match_all('/\bunset((?:\s+(?:"[A-Za-z_]\w*\[[^"]*\]"|\'[A-Za-z_]\w*\[[^\']*\]\'))+)/', $l, $m)) {
                foreach ($m[1] as $args) {
                    preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $args, $a, PREG_SET_ORDER);
                    foreach ($a as $x) {
                        if (str_contains($x[0], '$')) {
                            $drops[$x[0]] = str_replace('\\$', '$', $x[2] ?? $x[1]);
                        }
                    }
                }
            }
        }
    }
    $script = "cd $tmp || exit 1\nnames=( " . implode(' ', array_map('shellQuote', ENGINE_NAMES)) . " )\n";
    foreach ($drops as $arg => $plain) {
        preg_match('/^(\w+)\[(.*)\]$/s', $plain, $m);
        preg_match_all('/\$(\w+)/', $m[2], $v);
        // the key as every other line writes it: A[<subscript>]=...
        $set = implode('', array_map(fn ($n) => ctype_digit($n) ? 'set -- "$name"; ' : "$n=\"\$name\"; ", array_unique($v[1])));
        $script .= "for name in \"\${names[@]}\"; do ( declare -A {$m[1]}=(); $set k=\"{$m[2]}\"; {$m[1]}[\$k]=1; {$m[1]}[another]=2; {$m[1]}[third]=3; unset $arg; rc=\$?\n"
            . "  [[ -z \"\${{$m[1]}[\$k]+x}\" && \${#{$m[1]}[@]} == 2 && \"\${{$m[1]}[another]}\" == 2 && \$rc == 0 ]] || printf 'left: %s <%s>\\n' " . shellQuote($plain) . " \"\$name\" ) 2>/dev/null; done\n";
    }
    file_put_contents("$tmp/t.sh", $script . "[[ ! -e hit ]] || echo 'a name was more than a name'\necho done\n");
    check('engine names: the places that drop an entry were found (' . count($drops) . ')', count($drops) >= 25);
    same('engine names: dropped by its name, whatever is in it - that entry and no other, and a name is only ever a name', 'done',
        trim((string) shell_exec('bash ' . escapeshellarg("$tmp/t.sh") . ' 2>&1')));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A number of settings.ini or of a note is a number before anything is calculated with it */
function testEngineNumbers(): void
{
    $tmp = usbFilesTmp('numbers');
    same('engine numbers: num_of - whole numbers as bash calculates with them, anything else the other value',
        '5 5 5 8 0 0 0 7 7 7 7 0 123456789012345678 999999999999999999 999999999999999999 7',
        usbFilesSh($tmp, 'o=(); for v in 5 5.0 005 08 0 00 0.0; do o+=( "$(num_of "$v" 7)" ); done; for v in "" x 5.5 -1; do o+=( "$(num_of "$v" 7)" ); done;'
            . ' o+=( "$(num_of "a b")" "$(num_of 123456789012345678 7)" "$(num_of 1234567890123456789 7)" "$(num_of 99999999999999999999.0 7)" "$(num_of 00000000000000000007 1)" ); echo "${o[*]}"'));
    same('engine numbers: is_uint - only what can be calculated with as it stands', 'yyynnnnnn',
        usbFilesSh($tmp, 'for v in 0 7 123456789012345678 08 "" x 5.0 "1 2" 12345678901234567890; do is_uint "$v" && printf y || printf n; done'));
    $odd = 'UID[$(touch hit)]';
    foreach (['no number' => [$odd, '60 8 7 150 7 60'], 'with a leading zero' => ['08', '8 8 8 8 8 8'], 'a number' => ['12', '12 12 12 12 12 12'],
              'six digits' => ['999999', '999999 999999 36500 999999 999999 999999'], '19 digits' => ['9999999999999999999', '999999999 999999999 36500 999999999 999999999 999999999'],
              '20 digits' => ['99999999999999999999', '999999999 999999999 36500 999999999 999999999 999999999']] as $how => [$v, $want]) {
        file_put_contents("$tmp/settings.ini", "[general]\nkeep_logs = $v\nmin_free_gb = $v\n[btrfs]\nkeep_days = $v\nmin_free_gb = $v\n[drift]\nremind_days = $v\n[docker]\nstop_timeout = $v\n"
            . "[partner \"a1b2c3d4\"]\nname = vault\naddress = 192.0.2.1\nrate_mbit = $v\n");
        same("engine numbers: settings.ini, $how - what a run calculates with, and what is wrong is still said", [$want, $how === 'no number' ? '7 errors' : '0 errors'],
            explode("\n", usbFilesSh($tmp, "cd $tmp; load_settings; echo \"\$KEEP_LOGS \$MIN_FREE_GB \$BTRFS_KEEP_DAYS \$BTRFS_MIN_FREE_GB \$DRIFT_REMIND_DAYS \$DOCKER_STOP_TIMEOUT\";"
                . ' [[ $(( KEEP_LOGS + MIN_FREE_GB )) -gt 0 ]]; brake_floor_gb 1000 >/dev/null; echo "${#CFG_ERRORS[@]} errors"')));
        // the setup's line of a partner's rate, as it stands there; it goes on where a run stops
        $line = preg_match('/^\s*say .*\(pget "partner\|\$id\|rate_mbit.*$/m', (string) file_get_contents(OFFICE_DIR . '/backup/setup.sh'), $m) ? trim($m[0]) : 'false';
        $said = usbFilesSh($tmp, "cd $tmp; load_settings; declare -A P=(); for k in \"\${!CFG[@]}\"; do P[\$k]=\"\${CFG[\$k]}\"; done; id=a1b2c3d4; u=(); units=''; say() { printf '%s\\n' \"\$1\"; };"
            . ' ' . (preg_match('/^pget\(\).*$/m', (string) file_get_contents(OFFICE_DIR . '/backup/setup.sh'), $g) ? $g[0] : 'false') . "\n$line");
        same("engine numbers: the setup says a partner's rate, $how", [true, $how !== 'no number'], [str_contains($said, 'vault (a1b2c3d4, 192.0.2.1:22'), str_contains($said, ', at most ')]);
    }
    same('engine numbers: two retentions of one dataset - the longer of both; one that isn\'t three numbers lets nothing go', ['8 9 2', "$odd 1 1", '- 1', 'abc', 'abc'],
        explode("\n", usbFilesSh($tmp, "cd $tmp; _ret_max '08 1 2' '7 09 1'; _ret_max " . shellQuote("$odd 1 1") . " '1 1 1'; _ret_max '1 1 1' '- 1';"
            . ' snap_is_ours() { return 0; }; for r in "00 00 00" "0 0 0"; do printf "%s\n" t@a-20260101-0100 t@b-20260102-0100 t@c-20260103-0100 | zfs_prune_select "$r" | sort | sed "s/^t@//; s/-.*//" | tr -d "\n"; echo; done')));
    same('engine numbers: a retention «08 0 0» keeps eight days, not none', '2',
        usbFilesSh($tmp, 'snap_is_ours() { return 0; }; for i in 1 2 3 4 5 6 7 8 9; do echo "t@x-2026010$i-0100"; done >' . "$tmp/s; echo t@x-20260110-0100 >>$tmp/s; zfs_prune_select '08 0 0' <$tmp/s | wc -l"));
    $b = (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh');
    $drift = preg_match('/^.*last_t="\$\(.*drift\.ts.*$/m', $b, $m) ? trim($m[0]) : 'false';
    $f = "$tmp/data/state/drift.ts";
    foreach (['1700000000' => '1700000000', $odd => '0', '' => '0', 'a b' => '0'] as $v => $want) {
        file_put_contents($f, "$v\n");
        same("engine numbers: when drift was last told, noted as «" . ($v === $odd ? 'text' : $v) . '»', "$want ok",
            usbFilesSh($tmp, "cd $tmp; last_t=0; now=1700000001; $drift; (( now - last_t >= 0 )) && echo \"\$last_t ok\""));
    }
    check('engine numbers: … nothing of it was run', !file_exists("$tmp/hit"));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * prune_btrfs as it stands in backup.sh, with stand-ins for btrfs and df, in both languages a run may start with: seven days go as ever, and
 * whoever writes «very many» keeps every snapshot - also when no proper date comes out of it
 */
function testEngineBtrfsKeep(): void
{
    $tmp = usbFilesTmp('btrfs');
    preg_match('/^prune_btrfs\(\) \{\n.*?^\}/ms', (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh'), $m);
    check('btrfs keep: the function is there', isset($m[0]));
    file_put_contents("$tmp/prune.sh", ($m[0] ?? 'prune_btrfs() { :; }') . "\n");
    $ages = [1, 6, 8, 30, 90, 4000];
    $day = fn (int $d) => date('Ymd', strtotime("-$d days 12:00")) . '-0300';
    $prune = function (string $keep, string $lang, string $more = '') use ($tmp, $ages, $day): array {
        exec('rm -rf ' . escapeshellarg("$tmp/pool"));
        foreach ($ages as $d) {
            @mkdir("$tmp/pool/.btrfs-snap/" . $day($d), 0700, true);
        }
        file_put_contents("$tmp/settings.ini", "[btrfs]\nkeep_days = $keep\nmin_free_gb = 0\n");
        $out = usbFilesSh($tmp, "cd $tmp; load_settings; echo \"\${#CFG_ERRORS[@]} errors\"; source $tmp/prune.sh; TS=20990101-0100; INV_BASES=( tank ); declare -A INV_BASE_FS=( [tank]=btrfs ) INV_BASE_PATH=( [tank]=$tmp/pool ) NOT_LOOKED=() PK_BASE=();"
            . ' btrfs() { [[ "$1 $2" == "subvolume delete" ]] && rmdir -- "$3"; }; df() { printf "head\n/dev/x 1000000 1 999999 1%% /x\n"; }; ' . "$more prune_btrfs", "LC_ALL=$lang");
        return [array_values(array_filter($ages, fn ($d) => is_dir("$tmp/pool/.btrfs-snap/" . $day($d)))), str_contains($out, 'no snapshot is removed for its age'), str_contains($out, '0 errors')];
    };
    foreach (['C', 'en_US.UTF-8'] as $lang) {
        same("btrfs keep ($lang): 7 days, and written 007 - what is older goes, as ever", [[[1, 6], false, true], [[1, 6], false, true]], [$prune('7', $lang), $prune('007', $lang)]);
        foreach (['36500', '999999', '9999999999999999999', '99999999999999999999'] as $keep) {
            same("btrfs keep ($lang): $keep days - nothing goes", [$ages, false, true], $prune($keep, $lang));
        }
        foreach (['no date' => '', 'a year before 1' => '-7110126', 'too many digits' => '100000101'] as $how => $said) {
            same("btrfs keep ($lang): $how comes out of it - nothing goes for its age, and the log says so", [$ages, true, true], $prune('7', $lang, 'date() { [[ "$*" == *%Y%m%d* ]] && echo "' . $said . '" || command date "$@"; };'));
        }
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A disk's marker, field by field: each in its exact shape, or as if it weren't there */
function testEngineMarkerFields(): void
{
    $tmp = usbFilesTmp('marker');
    @mkdir("$tmp/data/state/target-aabbccdd", 0700, true);
    @mkdir("$tmp/fl", 0700, true);
    $id = '0123456789abcdef';
    $tok = 'fedcba9876543210';
    $read = function (string $marker, ?string $session = null) use ($tmp): array {
        file_put_contents("$tmp/fl/marker", $marker);
        @unlink("$tmp/data/state/target-aabbccdd/session.json");
        if ($session !== null) {
            file_put_contents("$tmp/data/state/target-aabbccdd/session.json", $session);
        }
        return explode('|', usbFilesSh($tmp, "cd $tmp; FL_ID=aabbccdd; FL_TMP=$tmp/fl; TGT[aabbccdd|fs_uuid]=11-22; files_rand() { echo aaaaaaaaaaaaaaaa; }; files_session_read; echo \"\$?|\$FL_DISK|\$FL_DISK_WAS|\$FL_TOKEN|\$FL_OPENS\""));
    };
    $m = fn (string $d, string $t, string $o) => "{\"v\":1,\"disk_id\":$d,\"token\":$t,\"opens\":$o}";
    same('marker: whole - as before', ['0', $id, 'new', $tok, '7'], $read($m("\"$id\"", "\"$tok\"", '7')));
    same('marker: the count written 5.0 or 1e3 - 5 and 1000', [['0', $id, 'new', $tok, '5'], ['0', $id, 'new', $tok, '1000']], [$read($m("\"$id\"", "\"$tok\"", '5.0')), $read($m("\"$id\"", "\"$tok\"", '1e3'))]);
    same('marker: none of the three - a disk from before them', ['0', 'aaaaaaaaaaaaaaaa', 'legacy', '', '0'], $read('{"v":1}'));
    foreach (['blanks in the id' => ['"a b UID[$(touch hit)]"', "\"$tok\"", '7', ['0', 'aaaaaaaaaaaaaaaa', 'legacy', $tok, '7']],
              'blanks in the token' => ["\"$id\"", '"a UID[$(touch hit)]"', '7', ['0', $id, 'new', '', '7']],
              'a line break in the id' => ["\"$id\\n9\"", "\"$tok\"", '7', ['0', 'aaaaaaaaaaaaaaaa', 'legacy', $tok, '7']],
              'the separator in the id' => ["\"$id\\u001f$tok\\u001f9\"", "\"$tok\"", '7', ['0', 'aaaaaaaaaaaaaaaa', 'legacy', $tok, '7']],
              'the count as text' => ["\"$id\"", "\"$tok\"", '"UID[$(touch hit)]"', ['0', $id, 'new', $tok, '0']],
              'the count far too big' => ["\"$id\"", "\"$tok\"", '1e300', ['0', $id, 'new', $tok, '0']],
              'the id a number' => ['12', "\"$tok\"", '7', ['0', 'aaaaaaaaaaaaaaaa', 'legacy', $tok, '7']]] as $how => [$d, $t, $o, $want]) {
        same("marker: $how - that field counts as absent, the others stay what they are", $want, $read($m($d, $t, $o)));
    }
    $ses = fn (string $o) => "{\"v\":1,\"fs_uuid\":\"11-22\",\"run\":\"r1\",\"open\":false,\"unclean\":[],\"trusted\":[],\"disks\":{\"$id\":{\"run\":\"r1\",\"open\":false,\"unclean\":[\"a b\"],\"trusted\":[],\"tokens\":[\"$tok\"],\"opens\":$o,\"seen\":1}}}";
    same('marker: the server\'s own notes know the disk - the higher count goes on, written 9.0 too', [['0', $id, 'same', $tok, '9'], ['0', $id, 'same', $tok, '9'], ['0', $id, 'same', $tok, '7']],
        [$read($m("\"$id\"", "\"$tok\"", '7'), $ses('9')), $read($m("\"$id\"", "\"$tok\"", '7'), $ses('9.0')), $read($m("\"$id\"", "\"$tok\"", '7'), $ses('"UID[$(touch hit)]"'))]);
    check('marker: … nothing of it was run', !file_exists("$tmp/hit"));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The numbers in a state's record on the disk: written 5.0 or 1e3 they are 5 and 1000; what a record says of a loss: numbers, or nothing */
function testEngineRecordNumbers(): void
{
    $tmp = usbFilesTmp('records');
    @mkdir("$tmp/fl", 0700, true);
    @mkdir("$tmp/data/state/target-aabbccdd", 0700, true);
    preg_match("/^UB_FILES_JUDGE='(.*?)'$/ms", (string) file_get_contents(OFFICE_DIR . '/backup/lib/files.sh'), $j);
    file_put_contents("$tmp/p", $j[1] ?? '');
    $sid = str_repeat('a', 16);
    $judge = function (string $suspect) use ($tmp, $sid): string {
        $st = '2026-01-02_0100';
        $rec = "{\"v\":1,\"state\":\"$st\",\"seq\":2.0,\"unit\":{\"kind\":\"share\",\"name\":\"x\",\"place\":false},\"run\":\"r1\",\"started\":1e3,\"copy_from\":1e3,\"finished\":2e3,\"source_time\":1,"
            . "\"files\":5.0,\"bytes\":1e3,\"parts\":[],\"empty\":[],\"bases\":[],\"missed\":[],\"vanished\":0,\"live\":[],\"suspect\":$suspect,\"confirmed\":null,\"server_id\":\"$sid\",\"complete\":true}";
        $neu = "{\"v\":1,\"phase\":\"copy\",\"checkpoint\":2e3,\"copy_from\":1e3,\"started\":1e3,\"tries\":2.0,\"seq\":3.0,\"run\":\"r2\",\"clean\":false,\"base\":null,\"server_id\":\"$sid\"}";
        file_put_contents("$tmp/l", "U\tShares/x\t\nD\tShares/x\t$st\nJ\tShares/x\t$st\nN\tShares/x\tneu\nJ\tShares/x\tneu\n");
        file_put_contents("$tmp/j", "{\"f\":\"/r/Shares/x/.uso/$st.json\",\"j\":$rec}\n{\"f\":\"/r/Shares/x/.uso/neu.json\",\"j\":$neu}\n");
        return (string) shell_exec("jq -nc --rawfile list $tmp/l --slurpfile js $tmp/j --arg root /r --argjson ids '[\"$sid\"]' --arg run now --argjson d 7 --argjson w 4 --argjson m 6 --argjson n 2"
            . " --argjson confirm '{}' --argjson unclean '[]' --argjson norecord false -f $tmp/p 2>&1");
    };
    file_put_contents("$tmp/fl/units.json", $judge('null'));
    same('records: a number written 5.0 or 1e3 - calculated with like 5 and 1000', '3 5 1000 998 1998 3',
        usbFilesSh($tmp, "U=\"\$(jq -c '.[0]' $tmp/fl/units.json)\"; q() { jq -r \"\$1\" <<<\"\$U\"; }; echo \"\$(( \$(q .neu.tries) + 1 )) \$(( \$(q '.states[0].files') )) \$(( \$(q '.states[0].bytes') ))"
            . ' $(( $(q ".states[0].copy_from") - 2 )) $(( $(q .neu.checkpoint) - 2 )) $(( $(q .next) - 1 ))"'));
    $say = 'FL_ID=aabbccdd; FL_TMP=' . "$tmp/fl; UB_FILES_TELL=1; warn_code() { local c=\"\$1\"; shift 2; args=( \"\$@\" ); ub_files_item; printf '%s ' \"\$c\"; printf '%s\\n' \"\${args[@]}\" | grep -E '^(was|files|files_before|bytes|bytes_before)=' | sort | paste -sd' '; }; files_suspects_say";
    $odd = '"UID[$(touch hit)]"';
    foreach (['whole' => ['{"why":["files"],"against":"2026-01-01_0100","files":[1000,5.0],"bytes":[1e4,1e3]}', 'target_files_suspect bytes=1000 bytes_before=10000 files=5 files_before=1000 was=2026-01-01_0100'],
              'less than half gone' => ['{"why":["disk"],"against":"2026-01-01_0100","files":[10,9],"bytes":[10,9]}', 'target_files_suspect_part bytes=9 bytes_before=10 files=9 files_before=10 was=2026-01-01_0100'],
              'text for numbers' => ["{\"against\":\"a\\tb\",\"files\":[$odd,$odd],\"bytes\":[$odd,\"1\\t2\"]}", 'target_files_suspect_part bytes=0 bytes_before=0 files=0 files_before=0 was=-'],
              'no lists at all' => ['{"files":7,"bytes":{"a":1}}', 'target_files_suspect_part bytes=0 bytes_before=0 files=0 files_before=0 was=-']] as $how => [$s, $want]) {
        file_put_contents("$tmp/fl/units.json", $judge($s));
        @unlink("$tmp/data/state/target-aabbccdd/told.json");
        same("records: a loss, $how", $want, usbFilesSh($tmp, "cd $tmp; $say"));
    }
    same('records: the words of a loss count only numbers', 'target_files_suspect_part', usbFilesSh($tmp, "cd $tmp; c=target_files_suspect; args=( 'files=UID[\$(touch hit)]' 'files_before=x y' 'bytes=08' 'bytes_before=9' ); ub_files_item; echo \$c"));
    file_put_contents("$tmp/data/state/target-aabbccdd/noroom.json", '{"Shares/x":{"need":5.0,"free":1e3,"at":2e3}}');
    same('records: what did not fit, written 5.0 or 1e3 - read as whole numbers', '0 looked=1 5000', usbFilesSh($tmp, "FL_ID=aabbccdd; FU_DIR=Shares/x; UB_FILES_RETRY=9999999999; looked=0; files_free() { looked=1; FL_AVAIL=5000; }; files_room_again; echo \"\$? looked=\$looked \$FL_AVAIL\""));
    check('records: … nothing of it was run', !file_exists("$tmp/hit"));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A VM's name out of a package: what libvirt and Unraid take goes on, anything else is refused before virsh is asked - and said */
function testRestoreVmName(): void
{
    $fine = ['W', 'Windows 11', "Ben's VM", 'Büro [alt]', 'a"b', 'x|y', 'cost$', 'a.b-c_d', str_repeat('n', 255)];
    $never = ['', '.', '..', 'a/b', "a\nb", "a\x07b", '-all', "\xff\xfe", str_repeat('n', 256)];
    $expr = ['x$(touch hit)', '`touch hit`', 'q[$(touch hit)]', 'a${x}', 'a$[1]'];
    $which = fn (array $names, bool $foreign) => array_values(array_filter($names, fn ($n) => rsVmNameOk($n, $foreign)));
    same('vm name: names people give pass, from here and from outside', [$fine, $fine], [$which($fine, false), $which($fine, true)]);
    same('vm name: what is no name never does', [[], []], [$which($never, false), $which($never, true)]);
    same('vm name: odd signs in a row - not from outside; a VM of this server keeps its name', [$expr, []], [$which($expr, false), $which($expr, true)]);
    $tmp = hardeningTmp('rs-vm-name');
    @mkdir("$tmp/bin", 0755, true);
    file_put_contents("$tmp/bin/virsh", "#!/bin/sh\necho \"\$*\" >>\"$tmp/virsh.log\"\nexit 0\n");
    chmod("$tmp/bin/virsh", 0755);
    $saved = $GLOBALS['rs'];
    $GLOBALS['rs']['data'] = "$tmp/rs";
    $oldBin = getenv('OFFICE_PARTNER_BIN');
    putenv("OFFICE_PARTNER_BIN=$tmp/bin");
    try {
        $id = '20261223-170000-abcd';
        rsPrivateDir(rsData());
        rsPrivateDir(rsDir($id));
        $define = function (string $name, string $inXml, bool $foreign) use ($tmp, $id): array {
            $j = ['id' => $id, 'aside' => [], 'stopped' => []];
            @unlink("$tmp/virsh.log");
            file_put_contents("$tmp/w.xml", "<domain type='kvm'><name>" . htmlspecialchars($inXml, ENT_XML1) . "</name><devices/></domain>");
            $r = rsDoDefine($j, ['do' => 'define', 'xml' => "$tmp/w.xml", 'name' => $name] + ($foreign ? ['foreign' => true] : []));
            return [$r['state'], $r['note'] ?? null, is_file("$tmp/virsh.log")];
        };
        same('vm name: the definition - an ordinary name as before, from here and from outside', [['ok', null, true], ['ok', null, true], ['ok', null, true]],
            [$define("Ben's VM [1]", "Ben's VM [1]", false), $define("Ben's VM [1]", "Ben's VM [1]", true), $define('a`b', 'a`b', false)]);
        same('vm name: … one that is none, or an odd one from outside: refused, virsh never asked', array_fill(0, 3, ['failed', 'start_vm_odd_name', false]),
            [$define('x$(touch hit)', 'x$(touch hit)', true), $define('-all', '-all', false), $define('W', '-all', false)]);
        // the whole libvirt archive of a partner's place: such a definition stays out of the image, with its autostart link, and is named
        @mkdir("$tmp/image/qemu/autostart", 0755, true);
        foreach (['Büro 1', 'x$(touch hit)', '-all'] as $n) {
            file_put_contents("$tmp/image/qemu/$n.xml", "<domain type='kvm'><name>" . htmlspecialchars($n, ENT_XML1) . '</name><devices/></domain>');
            symlink("../$n.xml", "$tmp/image/qemu/autostart/$n.xml");
        }
        $j = ['id' => $id, 'aside' => [], 'stopped' => []];
        $r = rsLvForeign($j, "$tmp/image", []);
        same('vm name: a partner\'s libvirt archive - an ordinary name stays, the two others left out and named', [['-all', 'x$(touch hit)'], ['Büro 1.xml'], ['Büro 1.xml']],
            [$r['left'] ?? null, array_map('basename', glob("$tmp/image/qemu/*.xml") ?: []), array_values(array_diff(scandir("$tmp/image/qemu/autostart") ?: [], ['.', '..']))]);
        // a command in a text or a step only from facts in their shape
        $nc = ['container' => 'nc; x', 'occ' => '/var/www/html/occ', 'user' => 'www-data'];
        $r = rsDoMaintenanceOff($j, $nc);
        same('nextcloud: facts not in their shape - the step names a command without them', ['warning', 'php occ maintenance:mode --off'], [$r['state'], $r['params']['command'] ?? null]);
    } finally {
        $GLOBALS['rs'] = $saved;
        putenv($oldBin === false ? 'OFFICE_PARTNER_BIN' : "OFFICE_PARTNER_BIN=$oldBin");
        hardeningRm($tmp);
    }
    $rs = (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore.php');
    $plan = substr($rs, (int) strpos($rs, 'function rsPlanVm('), 4000);
    check('vm name: the plan refuses it first - before libvirt is asked for the VMs, with no step', ($at = strpos($plan, "'restore_vm_name'")) !== false && $at < strpos($plan, 'rsVmStates()'));
    $fill = (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore-fill.php');
    same('nextcloud: every «Afterwards» that names a command goes through rsnFacts()', [1, 1, 1],
        [preg_match('/rsnFacts\(\$n\)\) !== null\) \{[^\n]*\n\s*\$plan\[.after.\]\[\] = \[.key. => .after\.nextcloud., .params. => \$f\]/', $rs),
         preg_match('/array_map\(.rsnFacts., \$ncOff\)\) as \$f\) \{\n\s*\$plan\[.after.\]\[\] = \[.key. => .after\.nextcloud_maintenance., .params. => \$f\]/', $rs),
         preg_match('/rsnFacts\(\$who\) !== null\) \{[^\n]*\n\s*\$plan\[.after.\]\[\] = \[.key. => .after\.nextcloud_maintenance./', $fill)]);
    $texts = array_map(fn ($l) => langFile(OFFICE_WEB . "/desks/restore/lang/$l.json"), ['en', 'de', 'it', 'fr', 'es']);
    same('vm name: said in five languages, with the name', 5, count(array_filter($texts, fn ($t) => str_contains($t['errors.restore_vm_name'] ?? '', '{name}') && isset($t['sn.start_vm_odd_name']))));
}

/**
 * The spellings bash expands a second time, or calculates with unread: none of them in the shell scripts. In single quotes (unset 'A[$k]')
 * an entry is found by its name; [[ -v A[$k] ]], ${A[$k]} and (( A[$k]++ )) on a named array are fine (tried on bash 5.3 with awkward names).
 */
function testShellSpelling(): void
{
    $rules = [
        'unset with the name expanded first: single quotes' => '/\bunset\s(?:[^;&|#]*\s)?(?:"[A-Za-z_]\w*\[[^"]*(?<!\\\\)\$|[A-Za-z_]\w*\[[^\]\'"]*\$)/',
        'test -v with the name expanded first: single quotes, or [[ -v A[$k] ]]' => '/(?:\btest|(?<!\[)\[)\s(?:!\s)?\s*-v\s+(?:"[A-Za-z_]\w*\[[^"]*(?<!\\\\)\$|[A-Za-z_]\w*\[\$)/',
        'an entry named to a command with the name expanded first: A[$k]=…' => '/\b(?:printf\s+-v|read\s[^;|<]*?|mapfile\s[^;|<]*?|readarray\s[^;|<]*?|wait\s+-p)\s*"[A-Za-z_]\w*\[[^"\]]*(?<!\\\\)\$/',
        'declare "A[$k]=…": A[$k]=…' => '/\b(?:declare|local|typeset|export|readonly)\s(?:-\w+\s+)*"?[A-Za-z_]\w*\[[^\]]*\$/',
        'let: (( … ))' => '/\blet\s+["\']?[A-Za-z_]\w*(?:\[[^\]]*\])?\s*(?:\+\+|--|[-+*\/%]?=)/',
        'a number of [[ -gt ]] unread: num_of, cfg_num' => '/(?:-(?:gt|ge|lt|le|eq|ne)\s+"?\$\((?:cfg|pget|old|cat|jq|get_ini_val)\s|\$\((?:cfg|pget|old|cat|jq|get_ini_val)\s[^()]*\)"?\s+-(?:gt|ge|lt|le|eq|ne)\s)/',
        'a variable named by another one' => '/\$\{![A-Za-z_]\w*[-}:]/',
    ];
    // where such a spelling is right, and why
    $fine = [
        'backup/lib/files.sh' => [
            '<<<"$FU_NJ")',            // units.json: files_judge has made its numbers plain
            '<<<"$FU_U")',
            '<<<"$nj")',
            '"${!j}$rel"', '"${!k}"',  // the function's own arguments by their number
        ],
        'backup/lib/common.sh' => ['"${!v-}"'],          // KCTX_VARS: the engine's own list of names
        'gather/consolidate_master.sh' => ['${!ev'],     // its own list of settings
    ];
    $look = function (string $l) use ($rules): array {
        $found = array_keys(array_filter($rules, fn ($re) => preg_match($re, $l) === 1));
        // what stands between (( and its )): a number a command gives goes through num_of
        for ($at = 0; ($at = strpos($l, '((', $at)) !== false; $at += 2) {
            for ($i = $at, $deep = 0; $i < strlen($l) && ($deep += $l[$i] === '(' ? 1 : ($l[$i] === ')' ? -1 : 0)) > 0; $i++);
            if (preg_match('/(?<!num_of ")\$\((?:cfg|pget|old|cat|jq|get_ini_val)\s/', substr($l, $at, $i - $at))) {
                $found[] = 'calculated with unread: num_of, cfg_num';
            }
        }
        return array_values(array_unique($found));
    };
    $hits = [];
    foreach (engineShellLines() as $f => $lines) {
        foreach ($lines as $i => $l) {
            foreach ($look($l) as $what) {
                if (!array_filter($fine[$f] ?? [], fn ($x) => str_contains($l, $x))) {
                    $hits[] = "$f:" . ($i + 1) . " $what";
                }
            }
        }
    }
    same('shell spelling: no name is expanded twice, no number calculated with unread', [], $hits);
    $bad = ['unset "A[$n]"', 'x; unset "A[k]" "B[a|$n|b]"; y', 'unset A[$n]', 'test -v "A[$n]"', '[ -v "A[$n]" ]', 'printf -v "A[$n]" %s x', 'read -r "A[$n]" <f', 'declare "A[$n]=1"', 'local -a "A[$n]=1"',
        'then let "n++"', '(( $(cfg "a|b") > 0 ))', '(( $(get_ini_val GLOBAL min_age) > 0 ))', '[[ 1 -gt $(pget "x") ]]', '(( $(jq -r .n f) > 1 ))', 'x=$(( $(cat f) + 1 ))', '[[ "$(jq -r .n f)" -gt 1 ]]', 'x="${!r}"'];
    same('shell spelling: … each of them would be found', [], array_values(array_filter($bad, fn ($l) => !$look($l))));
    $good = ["unset 'A[\$n]'", 'unset "A[\\$n]"', 'unset n "x"', '[[ -v A[$n] ]]', "test -v 'A[\$n]'", '(( A[$n]++ ))', 'A[$n]=1', 'for k in "${!A[@]}"; do', 'read -r a b <<<"${A[$n]}"', 'local x="${A[$n]}"',
        '(( $(num_of "$(cfg "a|b")") > 0 ))', 'x="$(num_of "$(cat "$f")")"', '# unset', 'outlet "x"', 'warn "let them go"',
        '(( n > 0 )) || w="$(jq -c . <<<"$w")"', 'x="$( (( n > 0 )) && cat f)"'];
    same('shell spelling: … and none of these', [], array_values(array_filter($good, fn ($l) => $look($l) !== [])));
}
