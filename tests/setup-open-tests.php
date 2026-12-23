<?php

declare(strict_types=1);

/*
 * Mr. Backupsy's setup and targets, 2.0.4 - what a play-through on a test server and a slip on a real one had found:
 *   K1   decisions that name only one share dropped every app, dump and VM source from settings.ini, unsaid
 *   K2   «Don't take it» in the apply dialog, and Apply took the new things in all the same
 *   M9   one tick sent everything off the premises, unlisted
 *   M7   a pattern that takes nearly everything of a share stayed unnoticed
 *   M15  a backup disk taken out and plugged in again could only be erased
 *   M1, M2, M6  a local time under «Last offsite», a package's warning without its reason, «7 d» for seven snapshots
 * (M12, the nearly full disk: tests/usb-write-tests.php testUsbWriteTight.)
 */

/** tests/setupopen.js once: its answer, [] when node is missing or it failed (said) */
function setupOpenPage(): array
{
    static $r = null;
    if ($r !== null) {
        return $r;
    }
    $node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_executable('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
    if ($node === '') {
        check('setup open: node is missing here - the page skipped', true);
        return $r = [];
    }
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(OFFICE_DIR . '/tests/setupopen.js') . ' ' . escapeshellarg(OFFICE_WEB . '/desks/backup/desk.js') . ' 2>&1');
    $j = json_decode($raw, true);
    check('setup open: the page ran under node', is_array($j), $raw);
    return $r = is_array($j) ? $j : [];
}

/** K1: decisions that lack something set up and still there are refused, by name - nothing is written, nothing started */
function testSetupIncomplete(): void
{
    $ini = "[general]\ndumps_share = Place\n[docker]\nknown = c1\n[app \"c1\"]\nkopia = yes\nfolder = appdata/c1\n[app \"gone\"]\nkopia = yes\n[dump \"mariadb\"]\ntype = mariadb\n"
        . "[nextcloud \"nc\"]\npreexisting_maintenance = abort\n[vm \"Win 11\"]\nmode = snapshot\nprepare = freeze\nkopia = yes\nfolder = domains/Win 11\n[vm \"local\"]\nmode = snapshot\nprepare = pause\n[share \"docs\"]\nmode = kopia\n";
    $data = BACKUP_DATA_DIR;
    $had = [is_file("$data/settings.ini") ? file_get_contents("$data/settings.ini") : null, is_file("$data/state/setup-plan.json") ? file_get_contents("$data/state/setup-plan.json") : null];
    $keep = array_intersect_key($GLOBALS, array_flip(['backupReady', 'backupLaunchTest']));
    @mkdir("$data/state", 0700, true);
    try {
        file_put_contents("$data/settings.ini", $ini);
        touch("$data/settings.ini", 1000);
        // the last look: the app «gone» is no more - its lines are in no proposal
        $p = ['general|dumps_share' => 'Place', 'docker|known' => ['c1'], 'app|c1|kopia' => 'yes', 'app|c1|folder' => ['appdata/c1'], 'dump|mariadb|type' => 'mariadb', 'nextcloud|nc|preexisting_maintenance' => 'abort',
            'vm|Win 11|mode' => 'snapshot', 'vm|Win 11|prepare' => 'freeze', 'vm|Win 11|kopia' => 'yes', 'vm|Win 11|folder' => ['domains/Win 11'], 'vm|local|mode' => 'snapshot', 'vm|local|prepare' => 'pause',
            'share|docs|mode' => 'kopia', 'share|Filme|mode' => 'kopia'];
        file_put_contents("$data/state/setup-plan.json", json_encode(['time' => 2000, 'P' => $p, 'shares' => [['name' => 'docs'], ['name' => 'Filme']], 'databases' => [], 'nextcloud' => [], 'containers' => [], 'vms' => [], 'partners' => []]));
        $ran = [];
        $GLOBALS['backupReady'] = fn (): string => '/engine';
        $GLOBALS['backupLaunchTest'] = function (array $a) use (&$ran): void { $ran[] = $a; };
        $file = "$data/state/setup-decisions.json";
        $ask = function (array $decisions, mixed $dropped = null) use (&$ran, $file): string {
            $ran = [];
            @unlink($file);
            try {
                backupSetupApply($decisions, 2000, null, $dropped);
                return 'ok ' . count($ran);
            } catch (Problem $e) {
                return $e->key . ' ' . ($e->params['names'] ?? '') . ' ' . count($ran) . (is_file($file) ? ' written' : '');
            }
        };
        // 2026-12-23 on a real server: one new share, nothing else - 31 sources were gone from settings.ini
        same('setup incomplete: one share alone - refused, what would fall out named (not the app that is gone, not the VM without a source of its own), nothing written, nothing started',
            'setup_incomplete c1, mariadb, nc, Win 11 0', $ask(['share|Filme|mode' => 'snapshot']));
        same('setup incomplete: every decision - goes', 'ok 1', $ask($p));
        $less = array_diff_key($p, ['app|c1|kopia' => 1, 'app|c1|folder' => 1, 'dump|mariadb|type' => 1]);
        same('setup incomplete: the app set lower on the page, its lines named as taken out - goes', 'ok 1', $ask($less, ['app|c1|kopia', 'app|c1|folder', 'dump|mariadb|type']));
        same('setup incomplete: … one of them not named - refused for that one', 'setup_incomplete mariadb 0', $ask($less, ['app|c1|kopia', 'app|c1|folder']));
        same('setup incomplete: `dropped` of another shape says nothing', 'setup_incomplete c1, mariadb 0', $ask($less, 'app|c1|kopia'));
        same('setup incomplete: a share left out keeps its line in settings.ini (setup.sh lays the rest over it) - no reason to refuse', 'ok 1', $ask(array_diff_key($p, ['share|docs|mode' => 1])));
        unlink("$data/settings.ini");
        same('setup incomplete: the first setup has nothing to lose', 'ok 1', $ask(['share|Filme|mode' => 'snapshot']));
    } finally {
        foreach (['settings.ini', 'state/setup-plan.json'] as $i => $f) {
            $had[$i] === null ? @unlink("$data/$f") : file_put_contents("$data/$f", $had[$i]);
        }
        @unlink("$data/state/setup-decisions.json");
        foreach (['backupReady', 'backupLaunchTest'] as $k) {
            unset($GLOBALS[$k]);
        }
        foreach ($keep as $k => $v) {
            $GLOBALS[$k] = $v;
        }
    }
    $r = setupOpenPage();
    if (!$r) {
        return;
    }
    same('setup incomplete (page): nothing changed - every saved line is sent, none named as taken out', ['dropped' => [], 'unsaid' => []], $r['nothing']);
    same('setup incomplete (page): two apps and a VM set lower - what goes is named line by line, nothing is missing unsaid',
        ['dropped' => ['app|c1|folder', 'app|c1|kopia', 'app|c1|kopia_retention', 'app|c2|folder', 'app|c2|kopia', 'dump|c2|type', 'vm|vm1|folder', 'vm|vm1|kopia'], 'unsaid' => []], $r['lowered']);
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    check('setup incomplete (page): refused, it looks again', str_contains($js, "j.error.key === 'setup_incomplete') { setupPlan(false, true); return true; }"));
}

/** K2: what is new can be left open on its own row - nothing of it is sent, and it stays so until it is decided */
function testSetupDecideLater(): void
{
    // the engine: --apply writes decisions, no proposals
    setupOpenEngineCheck();
    $r = setupOpenPage();
    if ($r) {
        $new = ['setup.new_vm vmnew', 'setup.new_app stack', 'setup.new_share Filme', 'setup.new_share Musik', 'appdata/newapp', 'appdata/newdb', 'appdata/loose'];
        same('later: before - seven new things, all taken in', [array_map(fn ($n) => [$n, false], $new), ['setup.apply_group_new {"n":7}']], [$r['before']['rows'], $r['before']['said']]);
        same('later: … what they bring along stands with them, not a second time among the changes (the known containers, the rules of their folders)', [], $r['before']['proposals']);
        same('later: «Take none of these» - nothing of them is sent: no share, VM, app, dump, container, no rule for a folder',
            [[], ['kopia', 'c1', 'c2', 'c3'], [], [], ['/kopia/'], ['/c1/', '/c2/', '/c3/'], false],
            [$r['none']['keys'] ?? null, $r['none']['known'] ?? null, $r['none']['run'] ?? null, $r['none']['skip'] ?? null, $r['none']['ignore'] ?? null, $r['none']['folders'] ?? null, $r['none']['dump'] ?? null]);
        same('later: … they stand under «left open», the changes hold only what is not new', [array_map(fn ($n) => [$n, true], $new), ['setup.apply_group_later {"n":7}'], ['flash|mode', 'libvirt|mode']],
            [$r['none']['rows'] ?? null, $r['none']['said'] ?? null, $r['none']['changes'] ?? null]);
        same('later: one new share taken in after all - it alone is sent, the rest stays open, nothing saved is missing',
            [['share|Filme|mode'], ['kopia', 'c1', 'c2', 'c3'], ['/kopia/'], ['flash|mode', 'libvirt|mode', 'share|Filme|mode'], []],
            [$r['one']['keys'] ?? null, $r['one']['known'] ?? null, $r['one']['ignore'] ?? null, $r['one']['changes'] ?? null, $r['one']['unsaid'] ?? null]);
        same('later: … remembered under each thing\'s own key (an app with the containers it was said of)',
            [['app|stack|decide_later', ['newapp', 'newdb']], ['share|Musik|decide_later', 'yes'], ['share|appdata|folders_later', ['loose']], ['vm|vmnew|decide_later', 'yes']], $r['one']['kept'] ?? null);
        same('later: a new plan - still open, and the user\'s other choice stays', [['share|Filme|mode'], 'snapshot', 6],
            [$r['replan']['keys'] ?? null, $r['replan']['docs'] ?? null, count(array_filter($r['replan']['rows'] ?? [], fn ($x) => $x[1]))]);
        same('later: one more new container of that app since - asked again', ['setup.new_app stack', false], $r['third'] ?? null);
        same('later: decided on its row - taken in with all that belongs to it, the note gone',
            [['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'], 'postgres', ['share|Musik|decide_later', 'share|appdata|folders_later', 'vm|vmnew|decide_later'], 3],
            [$r['taken']['known'] ?? null, $r['taken']['dump'] ?? null, $r['taken']['kept'] ?? null, count(array_filter($r['taken']['rows'] ?? [], fn ($x) => $x[1]))]);
        same('later: the backup place\'s own share can\'t be left open', [null], $r['place'] ?? null);
        same('later: declined before 2.0.4 - the list of known containers alone: its new app is taken in whole; a new share\'s mode: the share is left open, as the engine takes it now',
            [['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'], ['setup.new_share Musik', true]], [$r['old']['known'] ?? null, $r['old']['musik'] ?? null]);
        same('later: a default chosen for everything decides them too', 0, $r['preset'] ?? null);
    }

    // the notes end with what they are about - the second time the same name is new, it is asked again
    $all = ['share|Filme|decide_later' => ['value' => 'yes', 'time' => 100], 'share|Musik|decide_later' => ['value' => 'yes', 'time' => 100], 'vm|v|decide_later' => ['value' => 'yes', 'time' => 100],
        'app|a|decide_later' => ['value' => ['a1', 'a2'], 'time' => 100], 'app|b|decide_later' => ['value' => ['b1'], 'time' => 100], 'share|appdata|folders_later' => ['value' => ['x', 'y'], 'time' => 100],
        'share|asleep|folders_later' => ['value' => ['z'], 'time' => 100], 'share|fresh|decide_later' => ['value' => 'yes', 'time' => 300], 'general|keep_logs' => ['value' => '3', 'time' => 1]];
    $plan = ['time' => 200, 'O' => ['share|Filme|mode' => 'snapshot', 'share|fresh|mode' => 'off', 'vm|v|mode' => 'snapshot', 'docker|known' => ['a1', 'b1']],
        'shares' => [['name' => 'appdata', 'waiting' => [['dir' => 'y']]], ['name' => 'asleep', 'waiting' => [], 'pool_asleep' => true]]];
    $left = backupLaterStill($all, $plan);
    same('later (agent): once settings.ini knows it the note goes - a share, a VM, an app whose containers are all known; a folder that waits no more; not one said after that look, not a sleeping share\'s',
        ['share|Musik|decide_later', 'app|a|decide_later', 'share|appdata|folders_later', 'share|asleep|folders_later', 'share|fresh|decide_later', 'general|keep_logs'], array_keys($left));
    same('later (agent): … of a share\'s folders only the ones still waiting stay', ['y'], $left['share|appdata|folders_later']['value'] ?? null);
    check('later (agent): its keys go through «Leave out»\'s own checks', !array_filter(array_keys($all), fn ($k) => !preg_match(BACKUP_DECLINE_KEY, $k)));
}

/** … and the engine leaves it new: a share and a VM no decision names get no section, the next plan calls them new again */
function setupOpenEngineCheck(): void
{
    $tmp = hardeningTmp('setup-open');
    $mnt = "$tmp/mnt";
    $pool = "$mnt/maple";
    foreach (["$tmp/bin", "$tmp/fake", "$tmp/data/unraid-backup", "$tmp/boot/config/shares", "$pool/docs", "$pool/Filme", "$pool/Musik", "$pool/UnraidSecretaryOffice", "$mnt/user"] as $d) {
        @mkdir($d, 0755, true);
    }
    foreach (['docs', 'Filme', 'Musik', 'UnraidSecretaryOffice'] as $n) {
        touch("$tmp/boot/config/shares/$n.cfg");
        file_put_contents("$pool/$n/f", $n);
        @symlink("$pool/$n", "$mnt/user/$n");
    }
    $stub = fn (string $n, string $s) => file_put_contents("$tmp/bin/$n", "#!/bin/bash\n$s\n") && chmod("$tmp/bin/$n", 0755);
    $stub('docker', 'case "$1" in info) exit 0 ;; version) echo 29.0 ;; inspect) echo "[]" ;; esac; exit 0');
    $stub('virsh', 'case "$1" in list) echo Old; echo Neu ;; domstate) echo "shut off" ;; dominfo) echo "Autostart:      disable" ;; dumpxml) echo "<domain><devices></devices></domain>" ;; esac; exit 0');
    $stub('zfs', '[[ "$*" == *"-t filesystem"* ]] && cat "$FAKE/zfs.txt"; exit 0');
    $stub('mountpoint', '[[ "${@: -1}" == */user ]]');
    $stub('mount', 'mkdir -p "${@: -1}"');
    $stub('umount', 'exit 0');
    $stub('notify', 'exit 0');
    $z = fn ($n, $mp, $ref) => "$n\t$mp\ton\t" . crc32($n) . "\t$ref\t-\n";
    file_put_contents("$tmp/fake/zfs.txt", $z('maple', $pool, 1) . implode('', array_map(fn ($n) => $z("maple/$n", "$pool/$n", 5000), ['docs', 'Filme', 'Musik', 'UnraidSecretaryOffice'])));
    file_put_contents("$tmp/fake/mounts", "maple $pool zfs rw 0 0\n" . implode('', array_map(fn ($n) => "maple/$n $pool/$n zfs rw 0 0\n", ['docs', 'Filme', 'Musik', 'UnraidSecretaryOffice'])) . "shfs $mnt/user fuse.shfs rw 0 0\n");
    file_put_contents("$tmp/fake/disks.ini", "[\"maple\"]\nname=\"maple\"\nspundown=\"0\"\n");
    $data = "$tmp/data/unraid-backup";
    file_put_contents("$data/settings.ini", "[general]\nserver = Test\nmount_root = $mnt/addons/UnraidSecretaryOffice/backup-snapshots\nview_root = $mnt/addons/UnraidSecretaryOffice/btrfs-snap\nsnap_prefix = uso-backup-\n"
        . "dumps_share = UnraidSecretaryOffice\n[docker]\nstop = all\n[flash]\nmode = off\n[kopia]\nenabled = no\n[vm \"Old\"]\nmode = snapshot\nprepare = pause\n[share \"docs\"]\nmode = snapshot\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n");
    $env = "export PATH=$tmp/bin:\$PATH UB_DATA=$data UB_MNT=$mnt UB_BOOT=$tmp/boot UB_SHARES_CFG=$tmp/boot/config/shares UB_DISKS_INI=$tmp/fake/disks.ini UB_NOTIFY_BIN=$tmp/bin/notify UB_MOUNTS_FILE=$tmp/fake/mounts FAKE=$tmp/fake";
    $setup = fn (string $args) => (string) shell_exec('bash -c ' . escapeshellarg("$env UB_SIZE_TIMEOUT=0 UB_EXPLAIN=0; bash " . escapeshellarg(OFFICE_DIR . '/backup/setup.sh') . " $args </dev/null") . ' 2>&1');
    $plan = function () use ($setup, $data): array {
        $GLOBALS['setupOpenOut'] = $setup('--plan');
        $j = json_decode((string) @file_get_contents("$data/state/setup-plan.json"), true) ?: [];
        // new as the page tells it: a share settings.ini has no mode of, a VM the plan calls new
        $new = [];
        foreach ($j['shares'] ?? [] as $s) {
            $new[$s['name']] = !isset($j['O']["share|{$s['name']}|mode"]);
        }
        foreach ($j['vms'] ?? [] as $v) {
            $new["vm {$v['name']}"] = $v['why'] === 'new';
        }
        return [$j, $new];
    };
    [$j, $new] = $plan();
    same('later (engine): two new shares and a new VM', [true, true, false, true, false], [$new['Filme'] ?? null, $new['Musik'] ?? null, $new['docs'] ?? null, $new['vm Neu'] ?? null, $new['vm Old'] ?? null], (string) $GLOBALS['setupOpenOut']);
    // the page takes Filme in and leaves Musik and Neu open
    $dec = array_filter($j['P'] ?? [], fn ($k) => !preg_match('/^(share\|Musik|vm\|Neu)\|/', (string) $k), ARRAY_FILTER_USE_KEY);
    file_put_contents("$tmp/dec.json", json_encode(['share|Filme|mode' => 'snapshot'] + $dec + ['_retire_sources' => 'no']));
    $out = $setup("--apply=$tmp/dec.json");
    $ini = (string) @file_get_contents("$data/settings.ini");
    same('later (engine): Apply writes the share decided, none for the one left open (it was taken in as setup.sh would propose it), none for the VM, all the others as before',
        [true, false, false, true, true], [str_contains($ini, "[share \"Filme\"]\nmode = snapshot"), str_contains($ini, '[share "Musik"]'), str_contains($ini, '[vm "Neu"]'), str_contains($ini, '[vm "Old"]'), str_contains($ini, "[share \"docs\"]\nmode = snapshot")], $out . $ini);
    $said = array_values(array_filter(array_map(fn ($m) => in_array($m['code'] ?? '', ['share_open', 'vm_open'], true) ? [$m['code'], $m['level'], $m['params']] : null,
        json_decode((string) @file_get_contents("$data/state/setup-status.json"), true)['messages'] ?? [])));
    same('later (engine): … said once each, a hint', [['share_open', 'hint', ['share' => 'Musik']], ['vm_open', 'hint', ['vm' => 'Neu']]], $said, $out);
    [, $new] = $plan();
    same('later (engine): the next look calls them new again, the decided one no more', [false, true, true], [$new['Filme'] ?? null, $new['Musik'] ?? null, $new['vm Neu'] ?? null], (string) $GLOBALS['setupOpenOut']);
    // the backup place's share is always written: without it nothing could be kept
    file_put_contents("$data/settings.ini", (string) preg_replace('/\[share "UnraidSecretaryOffice"\][^\[]*/', '', $ini));
    file_put_contents("$tmp/dec.json", json_encode(array_filter(['share|Filme|mode' => 'snapshot'] + $dec, fn ($k) => !str_starts_with((string) $k, 'share|UnraidSecretaryOffice|'), ARRAY_FILTER_USE_KEY)));
    $out = $setup("--apply=$tmp/dec.json");
    check('later (engine): the backup place\'s own share gets its section without a decision', str_contains((string) @file_get_contents("$data/settings.ini"), '[share "UnraidSecretaryOffice"]'), $out);
    hardeningRm($tmp);
}

/** M9: before something goes offsite for the first time it is listed with its size, and the sum - on the switch and on top of the dialog */
function testSetupFirstOut(): void
{
    $r = setupOpenPage();
    if (!$r) {
        return;
    }
    same('first out: Kopia\'s own repository off - nothing leaves the house', [true, null], [array_key_exists('outOff', $r), $r['outOff'] ?? null]);
    same('first out: a USB disk took everything so far, now the switch: every share going there with its size (a VM\'s disks as Kopia reads them, in their share), the biggest first, and their sum',
        [[['appdata', 1000, []], ['Place', 1000, []], ['domains', 410, ['vm1']], ['docs', 300, []]], 2710, 0, true],
        [$r['outOn']['rows'] ?? null, $r['outOn']['bytes'] ?? null, $r['outOn']['unknown'] ?? null, $r['outOn']['sum'] ?? null]);
    same('first out: … the first thing the dialog before Apply says, each in the list, the sum, how long, the cost, and that there is no choice per target',
        ['callout warn bk-firstout', 'setup.out.title {"n":4}', 4, ['setup.out.title', 'setup.out.sum', 'setup.preset.kopia_time', 'setup.preset.kopia_cost', 'setup.out.keep_all']],
        [$r['outOn']['first'] ?? null, $r['outOn']['title'] ?? null, $r['outOn']['listed'] ?? null, $r['outOn']['said'] ?? null]);
    same('first out: what goes there already is no news; one more share is', [true, null, [['docs', 300]]], [array_key_exists('outSame', $r), $r['outSame'] ?? null, $r['outOne'] ?? null]);
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    check('first out: said under the switch too, before anything is applied', str_contains($js, "    const first = firstOutBox();\n    if (first) out.push(first);\n    out.push(el('p', 'callout', T('setup.kopia_recheck')));"));
}

/** M7: what a new rule takes is counted before Apply - as Kopia reads the rule, on the disks that are awake */
function testBackupIgnoreLook(): void
{
    $r = setupOpenPage();
    if ($r) {
        same('ignore look (page): the new rules per unit that goes to a target - not the rule of an app\'s own folder, an app\'s with its folder; what it has already apart',
            [['kind' => 'share', 'name' => 'appdata', 'add' => ['/cache/'], 'keep' => ['/kopia/', '/c1/']], ['kind' => 'share', 'name' => 'docs', 'add' => ['*.txt'], 'keep' => []],
             ['kind' => 'app', 'name' => 'c3', 'add' => ['/appdata/c3/logs/'], 'keep' => [], 'folder' => ['appdata/c3']]], $r['ignores'] ?? null);
        same('ignore look (page): a new rule for everything - every share going to a target', ['appdata', 'Place', 'docs', 'domains'], array_column($r['global'] ?? [], 0));
        same('ignore look (page): nearly all files (2010 of 2013) or nearly all bytes - a warning; all; a few - a plain line; none there; a global rule only where it takes much; asleep; a part and a rule nobody can read said too',
            [[['setup.ignore.most', true, 1]], [['setup.ignore.most', true, 1]], [['setup.ignore.all', true, 1]], [['setup.ignore.some', false, 1]], [['setup.ignore.empty', false, 1]], [], [['setup.ignore.asleep', false, 1]], [['setup.ignore.some', false, 3]]],
            $r['ignoreSay'] ?? null);
        $js = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
        check('ignore look (page): Apply waits for the count', str_contains($js, 'if (counting && dlg && dlg.buttons) dlg.buttons[1].disabled = true;') && str_contains($js, 'dlg.buttons[1].disabled = false; dlg.fit();'));
    }

    // the rules, against the port of Kopia's own matcher (tests/usb-write-tests.php): the same files, a «*» that ends in the next folder apart
    $files = ['a', 'b/a', 'b/c/a', 'ab/foo', 'afoo', 'x/afoo', 'cache/x', 'b/cache/x', 'Cache/x', 'b/c/cache', 'temp.tmp', 'b/temp.tmp', 'b/tmp', '#recycle/x', 'b/#recycle/x', 'b1', 'b2', 'b{1,2}', 'b/b1', 'x y/z', 'x y/b/z', '.Trash-99/x',
        'b/.DS_Store', 'logs/a.log', 'logs/old/a.log', 'b/logs/a.log', 'a.b.c', 'foo/bar/baz', 'foo/baz', 'q/foo/bar/baz', 'foo/x/y/baz', '-dash/x', '+ plus/x', 'secret/k', 'b/secret/k'];
    $rules = ['a', '/a', 'a/', '/a/', 'cache', 'cache/', '/cache/', '*.tmp', '/*.tmp', 'b/', '/b/c/', 'b/c', 'b/*.tmp', '**/cache/', '/**/secret/', '**/secret/', 'secret/**', '/b/**', '**/a.log', 'logs/**/a.log', 'foo/**/baz', '/foo/**/baz', '#recycle',
        '#recycle/', 'b{1,2}', 'b?', '/b?', 'b[12]', 'b[1-2]', '*', '/*', '/*/', '**', 'x y/', '/x y/z', '.Trash-*', '/.Trash-*/', '.DS_Store', 'a.*', '*.*.c', 'logs/*', '/logs/*.log', '-dash/', '+ plus', '/', 'foo/bar', 'a*', '/x*/', '**/*.tmp', '*foo'];
    $left = function (string $rule) use ($files): ?array {
        $re = backupIgnoreRule($rule);
        if ($re === null) {
            return null;
        }
        return array_values(array_filter($files, function (string $f) use ($re): bool {
            for ($p = '', $parts = explode('/', $f), $i = 0; $i < count($parts); $i++) {
                $p .= ($p === '' ? '' : '/') . $parts[$i];
                if ($re !== [] && ($i < count($parts) - 1 || !$re[1]) && preg_match($re[0], $p)) {
                    return false;
                }
            }
            return true;
        }));
    };
    $off = [];
    foreach ($rules as $rule) {
        if ($left($rule) !== ($want = UsbKopiaRule::taken([$rule], [], $files))) {
            $off[$rule] = [$left($rule), $want];
        }
    }
    same('ignore look: ' . count($rules) . ' rules on ' . count($files) . ' files - what Kopia would leave out', [], $off);
    same('ignore look: what isn\'t certain is said, never guessed', [null, null, null, null, null], array_map('backupIgnoreRule', ['!a', 'a\\*b', '//a', 'b[!1]', 'b[1']));

    // on the disk: the report's own case, and an app's folder read from the top of its source
    $tmp = hardeningTmp('ignore-look');
    $plan = BACKUP_DATA_DIR . '/state/setup-plan.json';
    $had = is_file($plan) ? file_get_contents($plan) : null;
    @mkdir(dirname($plan), 0700, true);
    file_put_contents($plan, json_encode(['shares' => [['name' => 'docs', 'locations' => 'maple, birch'], ['name' => 'appdata', 'locations' => 'maple'], ['name' => 'none', 'locations' => '-']]]));
    foreach (['maple/docs/a', 'maple/docs/old', 'birch/docs', 'maple/docs/.zfs/snapshot/x', 'maple/appdata/c3/logs', 'maple/appdata/c3/data'] as $d) {
        mkdir("$tmp/$d", 0755, true);
    }
    for ($i = 0; $i < 20; $i++) {
        file_put_contents("$tmp/" . ($i < 15 ? 'maple/docs/a' : 'birch/docs') . "/t$i.txt", 'x');
    }
    file_put_contents("$tmp/maple/docs/film.mkv", str_repeat('m', 5000));
    file_put_contents("$tmp/maple/docs/old/o.txt", 'old');
    file_put_contents("$tmp/maple/docs/.zfs/snapshot/x/t.txt", 'never looked at');
    file_put_contents("$tmp/maple/appdata/c3/logs/l", 'log');
    file_put_contents("$tmp/maple/appdata/c3/data/d", 'data!');
    symlink("$tmp/maple/appdata", "$tmp/maple/docs/link");
    $ask = function (mixed $units) use ($tmp): mixed {
        try {
            return backupIgnoreLook($units, $tmp)['units'];
        } catch (Problem $e) {
            return $e->key;
        }
    };
    $doc = ['kind' => 'share', 'name' => 'docs', 'add' => ['*.txt'], 'keep' => ['/old/']];
    $row = fn (string $key, int $f, int $b, int $hf, int $hb, array $more = []) => $more + ['key' => $key, 'files' => $f, 'bytes' => $b, 'hit_files' => $hf, 'hit_bytes' => $hb, 'part' => false, 'asleep' => [], 'unread' => []];
    same('ignore look: «*.txt» takes 20 of 22 (over both pools; what is left out already isn\'t counted, no look into .zfs, a link is one entry)', [$row('share|docs', 22, 5020, 20, 20)], $ask([$doc]));
    same('ignore look: an app\'s folder, its rule read from <share>/<folder>', [$row('app|c3', 2, 8, 1, 3)], $ask([['kind' => 'app', 'name' => 'c3', 'folder' => ['appdata/c3'], 'add' => ['/appdata/c3/logs/'], 'keep' => []]]));
    same('ignore look: … left out from above', [$row('app|c3', 2, 8, 2, 8)], $ask([['kind' => 'app', 'name' => 'c3', 'folder' => ['appdata/c3'], 'add' => ['/appdata/'], 'keep' => []]]));
    same('ignore look: a rule nobody can read for certain is named, the others count', ['!x'], $ask([['add' => ['!x', '*.txt']] + $doc])[0]['unread'] ?? null);
    same('ignore look: a sleeping disk is not looked at, and said', [['maple'], 5], (function () use ($doc, $tmp): array {
        $u = backupIgnoreCount(['key' => 'share|docs', 'tops' => [['maple', "$tmp/maple/docs", ''], ['birch', "$tmp/birch/docs", '']], 'add' => $doc['add'], 'keep' => []], ['maple' => true], hrtime(true) + 1e9);
        return [$u['asleep'], $u['files']];
    })());
    same('ignore look: the time over - what was seen until then is said as a part', true, (function () use ($tmp): bool {
        mkdir("$tmp/maple/many");
        for ($i = 0; $i < 300; $i++) {
            touch("$tmp/maple/many/$i");
        }
        return backupIgnoreCount(['key' => 'share|many', 'tops' => [['maple', "$tmp/maple/many", '']], 'add' => ['x'], 'keep' => []], [], 0)['part'];
    })());
    same('ignore look: only what the plan knows - another share, a way up, no rules, another shape', ['bad_request', 'bad_request', 'no_selection', 'bad_request', 'bad_request'],
        [$ask([['name' => 'etc'] + $doc]), $ask([['kind' => 'app', 'name' => 'x', 'folder' => ['appdata/../../etc'], 'add' => ['a'], 'keep' => []]]), $ask([['add' => []] + $doc]), $ask('docs'), $ask([['kind' => 'host'] + $doc])]);
    $had === null ? @unlink($plan) : file_put_contents($plan, $had);
    hardeningRm($tmp);
}

/** M15: «Add target…» with a backup disk of the office's - taking it up again comes first and is chosen, erasing it stands behind */
function testBackupTargetAgain(): void
{
    $r = setupOpenPage();
    if (!$r) {
        return;
    }
    same('target again: this server\'s own disk - «Take it up again» first and chosen, then erasing; another server\'s: taking it over first', [
        [[true, false], ['tw.uso_keep', 'tw.uso_wipe'], 'tw.uso_mine'], [[true, false], ['tw.uso_take', 'tw.uso_wipe'], 'tw.uso_other']], $r['again'] ?? null);
    same('target again: «Next» goes to Mr. Restori, with this very disk', '#/restore/adopt?disk=aa-bb', $r['againGo'] ?? null);
    same('target again: he isn\'t hired - said, nothing happens', [false, null, false], $r['againNoRestori'] ?? null);
    same('target again: erasing - only then the formatting\'s own step, with its warning', [true, null, ['tw.back', 'tw.format'], 1], $r['againWipe'] ?? null);
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    check('target again: no way from the disks to formatting such a disk without that question', str_contains($js, "(twFormattable(x, look) === 'uso' ? twOffice(x) : twConfirm(x))"));
    $rs = (string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js');
    check('target again: Mr. Restori looks for the disks and opens «Take over this disk…» for exactly that one', str_contains($rs, "const f = targets().found.find((x) => x.fs_uuid === adopt);")
        && str_contains($rs, "(f.mode === 'files' ? filesAdoptDialog : adoptDialog)(f)"));
    check('target again: … as this server\'s own, not as another\'s, under the name it had', str_contains($rs, "const back = !f.own && f.whose === 'mine';") && substr_count($rs, '(back && f.target_name ? { name: f.target_name } : {})') === 2);
}

/** M1, M2, M6, the GUIDE (M3, M4) and Unraid's licence: what is said is what is */
function testBackupSaidRight(): void
{
    $r = setupOpenPage();
    if ($r) {
        same('last offsite: a package\'s time on this server says «here»; with a copy offsite its time - its own source\'s, else its share\'s, a failed one\'s last good; nothing without either',
            ['last_here {"when":"rel(100)"}', 'rel(50)', 'rel(70)', 'rel(40)', 'last_here {"when":"rel(100)"}', 'last_here {"when":"rel(100)"}', ''], $r['last'] ?? null);
        same('package: its reasons in words, none for an older package', ['pk.why.no_compose; pk.why.dump_failed', '', ''], $r['why'] ?? null);
    }
    $sh = (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh');
    preg_match_all('/pkg_mark (?:apps|vms) "\$f" (?:warnings|errors)([^\n;}]*)/', $sh, $m);
    $codes = array_values(array_unique(array_filter(array_map('trim', $m[1]))));
    sort($codes);
    same('package: every warning of the engine\'s has its reason but the one about the manifest itself', [7, 2], [count($codes), count(array_filter($m[1], fn ($x) => trim($x) === ''))], implode(' ', $codes));
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $j = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/backup/lang/$l.json"), true);
        same("package: … each in words ($l)", [], array_values(array_filter($codes, fn ($c) => !isset($j["pk.why.$c"]))));
        check("the backup place's flash archive: Unraid's licence, not the office's ($l)", !array_filter(['partner.place_takes_flash', 'partner.place_takes_flash_old'], fn ($k) => !str_contains((string) $j[$k], 'Unraid')));
        check("Kopia doesn't see a mount: the restart is named ($l)", !array_filter(['setup.k_problem.probe', 'setup.msg.kopia_probe_unseen', 'warn_code.target_not_visible'], fn ($k) => !str_contains((string) $j[$k], 'Unassigned Devices')));
        check("a disk that isn't empty: both plugins named ($l)", !array_filter(['tdisk.verdict.foreign', 'tw.leftover_off'], fn ($k) => !str_contains((string) $j[$k], 'Unassigned Devices Plus')));
    }
    $guide = (string) file_get_contents(OFFICE_DIR . '/docs/GUIDE.md');
    check('GUIDE: a new share is in no backup until it is decided', str_contains($guide, 'A new share is not backed up at all') && !str_contains($guide, 'A new app, VM or share, or a folder of none, stays local'));
    check('GUIDE: how a USB disk gets empty, both plugins and Kopia\'s restart', str_contains($guide, '*Unassigned Devices Plus*') && str_contains($guide, 'restart it on the Docker page'));
}
