<?php

declare(strict_types=1);

/*
 * Mr. Backupsy's setup and targets, 2.0.4 - what a play-through on a test server and a slip on a real one had found:
 *   K1   decisions that name only one share dropped every app, dump and VM source from settings.ini, unsaid
 *   K2   «Leave out» in the apply dialog, and Apply took the new things in all the same
 *   M9   one tick sent everything off the premises, unlisted
 *   M7   a pattern that takes nearly everything of a share stayed unnoticed
 *   M15  a backup disk taken out and plugged in again could only be erased
 *   M1, M2, M6  a local time under «Last offsite», a package's warning without its reason, «7 d» for seven snapshots
 * K23 (2.1.1): «Leave out» on a new thing was read as «don't back it up», and it was asked about for ever - «No, for good» beside «Decide later».
 * K24 (2.1.1): a USB disk full for days was announced as «the first copy» every night - testBackupTargetFull, the page: tests/backuptiles.js.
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
        $ask = function (array $decisions, mixed $dropped = []) use (&$ran, $file): string {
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
        // W2: a page opened before the update knows no `dropped` - and has no words for a new key (it says only «Error «<key>»»)
        same('setup incomplete: a page from before the update - refused too, nothing written, with a key 2.0.3 has words for', 'stale_page c1, mariadb 0', $ask($less, null));
        $old = ['errors.stale_page'];         // public/lang of 2.0.3, all five: «the page is out of date … Reload it»
        same('setup incomplete: … said without anything the old page would have to fill in', [], array_values(array_filter(['en', 'de', 'it', 'fr', 'es'],
            fn ($l) => ($t = (string) (json_decode((string) file_get_contents(OFFICE_WEB . "/lang/$l.json"), true)[$old[0]] ?? '')) === '' || str_contains($t, '{'))));
        same('setup incomplete: … such a page that leaves nothing out goes on as before', 'ok 1', $ask($p, null));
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
    // a stack set up for offsite whose containers all got new names counts as new: never lowered by itself, and what goes is shown
    same('setup incomplete (page): a stack set up for offsite, every container with a new name - it stays offsite, nothing is missing, nothing named as taken out',
        ['level' => 2, 'kopia' => 'yes', 'unsaid' => [], 'dropped' => [], 'said' => 1], $r['renamed'] ?? null);
    same('setup incomplete (page): … nor does a default for new things lower it', 2, $r['renamedPreset'] ?? null);
    same('setup incomplete (page): … set lower by the user: the dialog shows each line that goes, though the app counts as new - and only those are named as taken out',
        ['level' => 1, 'kopia' => null, 'unsaid' => [], 'dropped' => ['app|immich|folder', 'app|immich|kopia', 'app|immich|kopia_retention'], 'rows' => [true, true, true]], $r['lowerNew'] ?? null);
    same('setup incomplete (page): ninety changes - the rest is counted, and a line that goes is among the listed',
        ['more' => ['setup.apply_more {"n":16}'], 'dropped' => ['vm|vm1|folder', 'vm|vm1|kopia'], 'unsaid' => [], 'others' => ['vm|vm1|folder', 'vm|vm1|kopia', 'dump|newdb|type', 'flash|mode', 'libvirt|mode', 'share|domains|mode'], 'vm' => 1], $r['many'] ?? null);
}

/** K2: what is new can be left open on its own row - nothing of it is sent, and it stays so until it is decided */
function testSetupDecideLater(): void
{
    // the engine: --apply writes decisions, no proposals
    setupOpenEngineCheck();
    setupOpenEngineFirst();
    $r = setupOpenPage();
    if ($r) {
        $new = ['setup.new_vm vmnew', 'setup.new_app stack', 'setup.new_share Filme', 'setup.new_share Musik', 'appdata/newapp', 'appdata/newdb', 'appdata/loose'];
        same('later: before - seven new things, all taken in', [array_map(fn ($n) => [$n, false], $new), ['setup.apply_group_new {"n":7}']], [$r['before']['rows'], $r['before']['said']]);
        same('later: … what they bring along stands with them, not a second time among the changes (the known containers, the rules of their folders)', [], $r['before']['proposals']);
        same('later: «Take none of these» - nothing of them is sent: no share, VM, app, dump, container, no rule for a folder',
            [[], ['kopia', 'c1', 'c2', 'c3'], [], [], ['/kopia/'], ['/c1/', '/c2/', '/c3/'], false],
            [$r['none']['keys'] ?? null, $r['none']['known'] ?? null, $r['none']['run'] ?? null, $r['none']['skip'] ?? null, $r['none']['ignore'] ?? null, $r['none']['folders'] ?? null, $r['none']['dump'] ?? null]);
        same('later: … they stand under «left open», the changes hold only what is not new (no rule for the folder of the VM either: «domains» goes offsite already)', [array_map(fn ($n) => [$n, true], $new), ['setup.apply_group_later {"n":7}'], ['flash|mode', 'libvirt|mode']],
            [$r['none']['rows'] ?? null, $r['none']['said'] ?? null, $r['none']['changes'] ?? null]);
        same('later: … nor when settings.ini lacks the empty lists, as setup.sh writes it - no line «containers that keep running» for an app left open',
            [$r['none']['changes'] ?? null, []], [$r['bare']['changes'] ?? null, $r['bare']['run'] ?? null]);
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
        same('later: declined in 2.0.3, the whole list of known containers - the new app it was said of stays open after the update, nothing of it is sent or listed; a new share\'s mode the same',
            [['kopia', 'c1', 'c2', 'c3'], [], false, [['setup.new_app stack', true], ['setup.new_share Musik', true]], []],
            [$r['old']['known'] ?? null, $r['old']['run'] ?? null, $r['old']['dump'] ?? null, $r['old']['rows'] ?? null, $r['old']['docker'] ?? null]);
        same('later: … taken in on its row - whole, and the old notes are gone', [['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'], ['share|Musik|mode']], [$r['oldTaken']['known'] ?? null, $r['oldTaken']['kept'] ?? null]);
        same('later: … only «keeps running» declined there - known, and stopped for the snapshot like any other', [6, []], $r['oldStop'] ?? null);
        same('later: a default chosen for everything decides them too', 0, $r['preset'] ?? null);
        setupOpenFirstTime($r);
        setupOpenLists($r);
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
    // 2.0.3's whole list: what it was said of holds while that container is there - a second one of the name is asked about
    $known = fn (array $now, array $o = ['old']) => backupLaterStill(['docker|known' => ['value' => ['old', 'n1', 'n2'], 'time' => 100]], ['time' => 200, 'docker_service' => true, 'O' => ['docker|known' => $o],
        'containers' => array_map(fn ($n) => ['name' => $n], $now)])['docker|known']['value'] ?? null;
    same('later (agent): the list of known containers 2.0.3 left out - a container gone, its name goes; none left, the note goes; Docker without an answer says nothing; one known now stays in it',
        [['old', 'n1', 'n2'], ['old', 'n1'], null, ['old', 'n1', 'n2'], ['old', 'n1', 'n2']], [$known(['old', 'n1', 'n2']), $known(['old', 'n1']), $known(['old', 'x']), $known([]), $known(['old', 'n2'], ['old', 'n1'])]);
    check('later (agent): its keys go through «Leave out»\'s own checks', !array_filter(array_keys($all), fn ($k) => !preg_match(BACKUP_DECLINE_KEY, $k)));
}

/** S1: something new left open in a share that goes to Kopia for the first time stays here - the page writes it down, and says it */
function setupOpenFirstTime(array $r): void
{
    $here = 'setup.later_here';
    same('later: a VM raised to offsite takes its share there for the first time, the new VM in it left open - its folder stays out, said on its row and in the list of what goes',
        ['domains' => ['kopia', ['/vmnew/']], 'appdata' => ['snapshot', []], 'out' => [['domains', 400, ['vmnew']]], 'how' => [['vm:vmnew', $here]]], $r['firstVm'] ?? null);
    same('later: … the other way round, left open first', $r['firstVm'] ?? false, $r['firstVm2'] ?? null);
    same('later: … an app the same: the new app\'s folders stay out like those of the apps only local', ['domains' => ['snapshot', []], 'appdata' => ['kopia', ['/c2/', '/c3/', '/newapp/', '/newdb/']],
        'out' => [['appdata', 1000, ['stack', 'c2', 'c3']]], 'how' => [['app:stack:stack', $here]]], $r['firstApp'] ?? null);
    same('later: … the new VM itself raised, then left open: its share goes nowhere, nothing is left behind', ['domains' => ['snapshot', []], 'appdata' => ['snapshot', []], 'out' => null, 'how' => [['vm:vmnew', '']]], $r['firstBack'] ?? null);
    same('later: … a share that went out so far without a record of its folders keeps the copy of what is left open in it - only one nothing took copies of yet goes for the first time',
        [['kopia', [], ['']], ['kopia', ['/vmnew/'], [$here]]], $r['went'] ?? null);
    same('later: … only a USB disk took copies so far - «offsite» switched on with this Apply is the first time to the cloud, what is left open stays here; not switched on - it goes on as it did',
        [['kopia', ['/vmnew/'], [$here]], ['kopia', [], ['']]], $r['usb'] ?? null);
    same('later: one new container of a known app left open - its folder is not the app\'s yet, the app\'s own level stays lit; nothing lit for a new app left open',
        ['folder' => ['appdata/c1'], 'lit' => ['setup.level.2'], 'row' => [['app:stack:s1', true], ['app:stack:s1', true]], 'newLit' => []], $r['member'] ?? null);
}

/** S3: an exception, a folder and a partner the user chose stay, whatever is left open, taken in or proposed anew for the same lists */
function setupOpenLists(array $r): void
{
    $h = $r['his'] ?? [];
    $known = ['/c1/', '/c2/', '/c3/', '/loose/'];
    $all = ['ignore' => ['/newapp/', '/newdb/', '/private/'], 'known' => $known, 'partner' => ['aaaaaaaa']];
    same('later: his exception, the folder he sends, his partner, the rule he took out', $all, $h['before'] ?? null);
    same('later: … an app of the same share left open - they stay', ['ignore' => ['/private/']] + $all, $h['left'] ?? null);
    same('later: … taken in after all - they stay', $all, $h['taken'] ?? null);
    same('later: … everything left open - the folder itself is open then, the rest stays', ['ignore' => ['/private/'], 'known' => array_slice($known, 0, 3), 'partner' => ['aaaaaaaa']], $h['none'] ?? null);
    same('later: … a new look that proposes other lists - his part goes onto the new ones', ['ignore' => ['/kopia/', '/logs/', '/newapp/', '/newdb/', '/later/', '/private/'], 'known' => $known, 'partner' => ['bbbbbbbb', 'aaaaaaaa']], $h['look'] ?? null);
    same('later: … a partner that is no more doesn\'t come back with it', [], $h['gone'] ?? null);
    same('later: … a share an app had raised goes back with it, the one he set stays', ['snapshot', 'snapshot'], $h['modes'] ?? null);
    same('later: … a share an app takes along (its tick), set to «off» or to «offsite» by him before: as it stood; the app that raised it left open itself - his own level again',
        ['off' => ['snapshot', 'snapshot'], 'out' => ['kopia', 'kopia'], 'left' => ['kopia', 'snapshot']], $h['along'] ?? null);
}

/** S1, the engine: the first record of a share takes in no folder that belongs only to something new nobody decided about - whatever sent the decisions */
function setupOpenEngineFirst(): void
{
    $tmp = hardeningTmp('setup-first');
    $mnt = "$tmp/mnt";
    $pool = "$mnt/maple";
    foreach (["$tmp/bin", "$tmp/fake", "$tmp/data/unraid-backup", "$tmp/boot/config/shares", "$pool/domains/Alt", "$pool/domains/Neu", "$pool/appdata/a", "$pool/appdata/b", "$pool/appdata/both", "$pool/appdata/loose", "$pool/UnraidSecretaryOffice", "$mnt/user"] as $d) {
        @mkdir($d, 0755, true);
    }
    $names = ['domains', 'appdata', 'UnraidSecretaryOffice'];
    foreach ($names as $n) {
        touch("$tmp/boot/config/shares/$n.cfg");
        @symlink("$pool/$n", "$mnt/user/$n");
    }
    file_put_contents("$tmp/boot/config/docker.cfg", "DOCKER_APP_CONFIG_PATH=\"/mnt/user/appdata/\"\n");
    file_put_contents("$tmp/boot/config/domain.cfg", "SERVICE=\"enable\"\nDOMAINDIR=\"/mnt/user/domains/\"\n");
    foreach (['Alt', 'Neu'] as $n) {
        file_put_contents("$pool/domains/$n/vdisk1.img", $n);
    }
    $stub = fn (string $n, string $s) => file_put_contents("$tmp/bin/$n", "#!/bin/bash\n$s\n") && chmod("$tmp/bin/$n", 0755);
    $ct = fn (string $n, array $dirs) => ['Name' => "/$n", 'Id' => "id-$n", 'Config' => ['Image' => $n, 'Env' => [], 'Labels' => new stdClass()], 'State' => ['Running' => true], 'HostConfig' => ['NetworkMode' => 'bridge'],
        'Mounts' => array_map(fn ($d) => ['Type' => 'bind', 'Source' => "$mnt/user/appdata/$d", 'Destination' => "/$d", 'RW' => true], $dirs)];
    file_put_contents("$tmp/fake/inspect.json", json_encode([$ct('a', ['a', 'both']), $ct('b', ['b', 'both'])]));
    $stub('docker', 'case "$1" in info) exit 0 ;; version) echo 29.0 ;; ps) printf "id1\nid2\n" ;; inspect) [[ "$2" == -f ]] && { echo true; exit 0; }; cat "$FAKE/inspect.json" ;; exec) exit 1 ;; esac; exit 0');
    $stub('virsh', 'case "$1" in list) echo Alt; echo Neu ;; domstate) echo "shut off" ;; dominfo) echo "Autostart:      disable" ;; dumpxml) echo "<domain><devices></devices></domain>" ;; domblklist) echo "file disk hdc ' . $mnt . '/user/domains/${@: -1}/vdisk1.img" ;; esac; exit 0');
    $stub('zfs', '[[ "$*" == *"-t filesystem"* ]] && cat "$FAKE/zfs.txt"; exit 0');
    $stub('mountpoint', '[[ "${@: -1}" == */user ]]');
    foreach (['mount' => 'mkdir -p "${@: -1}"', 'umount' => 'exit 0', 'notify' => 'exit 0'] as $n => $s) {
        $stub($n, $s);
    }
    $z = fn ($n, $mp, $ref) => "$n\t$mp\ton\t" . crc32($n) . "\t$ref\t-\n";
    file_put_contents("$tmp/fake/zfs.txt", $z('maple', $pool, 1) . implode('', array_map(fn ($n) => $z("maple/$n", "$pool/$n", 5000), $names)));
    file_put_contents("$tmp/fake/mounts", "maple $pool zfs rw 0 0\n" . implode('', array_map(fn ($n) => "maple/$n $pool/$n zfs rw 0 0\n", $names)) . "shfs $mnt/user fuse.shfs rw 0 0\n");
    file_put_contents("$tmp/fake/disks.ini", "[\"maple\"]\nname=\"maple\"\nspundown=\"0\"\n");
    $data = "$tmp/data/unraid-backup";
    // a USB disk of plain files is the target: no Kopia container needed for the folders to be recorded
    file_put_contents("$data/targets.ini", "[target \"a0000001\"]\nkind = usb\nmode = files\nname = USB\nfs_uuid = aaaa-0001\nfolder = Tower\n");
    file_put_contents("$data/settings.ini", "[general]\nserver = Test\nmount_root = $mnt/addons/UnraidSecretaryOffice/backup-snapshots\nview_root = $mnt/addons/UnraidSecretaryOffice/btrfs-snap\nsnap_prefix = uso-backup-\n"
        . "dumps_share = UnraidSecretaryOffice\n[docker]\nstop = all\nknown = a\n[flash]\nmode = off\n[kopia]\nenabled = no\n[vm \"Alt\"]\nmode = snapshot\nprepare = pause\n"
        . "[share \"domains\"]\nmode = snapshot\n[share \"appdata\"]\nmode = snapshot\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n");
    $env = "export PATH=$tmp/bin:\$PATH UB_DATA=$data UB_MNT=$mnt UB_BOOT=$tmp/boot UB_SHARES_CFG=$tmp/boot/config/shares UB_DISKS_INI=$tmp/fake/disks.ini UB_NOTIFY_BIN=$tmp/bin/notify UB_MOUNTS_FILE=$tmp/fake/mounts FAKE=$tmp/fake";
    $setup = fn (string $args) => (string) shell_exec('bash -c ' . escapeshellarg("$env UB_SIZE_TIMEOUT=0 UB_EXPLAIN=0; bash " . escapeshellarg(OFFICE_DIR . '/backup/setup.sh') . " $args </dev/null") . ' 2>&1');
    $was = (string) file_get_contents("$data/settings.ini");
    $out = $setup('--plan');
    $p = json_decode((string) @file_get_contents("$data/state/setup-plan.json"), true)['P'] ?? [];
    $dec = array_filter($p, fn ($k) => !str_starts_with((string) $k, 'vm|Neu|'), ARRAY_FILTER_USE_KEY);
    $dec = ['share|domains|mode' => 'kopia', 'share|appdata|mode' => 'kopia', 'docker|known' => ['a'], 'docker|no_stop' => [], '_retire_sources' => 'no'] + $dec;
    file_put_contents("$tmp/dec.json", json_encode($dec));
    $out .= $setup("--apply=$tmp/dec.json");
    $ini = (string) @file_get_contents("$data/settings.ini");
    $of = function (string $s) use (&$ini): ?array { return preg_match('/\[share "' . $s . '"\]\n(.*?)(?=\n\[|\z)/s', $ini, $m) && preg_match_all('/^kopia_known = (.*)$/m', $m[1], $k) ? $k[1] : null; };
    same('later (engine): two shares go to a target for the first time - recorded without the folder of the new VM and of the new app nobody decided about; one a known app uses too, and one of nobody, go as they did',
        [['/Alt/'], ['/a/', '/both/', '/loose/']], [$of('domains'), $of('appdata')], $out . $ini);
    $said = array_values(array_filter(array_map(fn ($m) => match ($m['code'] ?? '') { 'new_folder_local' => ($m['params']['share'] ?? '') . '/' . ($m['params']['folder'] ?? ''), 'folders_open' => ($m['params']['share'] ?? '') . ': ' . ($m['params']['list'] ?? ''), default => null },
        json_decode((string) @file_get_contents("$data/state/setup-status.json"), true)['messages'] ?? [])));
    sort($said);
    same('later (engine): … said: they stay here until it is decided; one whose app also uses a folder that goes gets a rule - it would have gone along with it', [['appdata: b', 'domains/Neu'], true],
        [$said, (bool) preg_match('/\[share "appdata"\]\n(?:(?!\n\[).)*?kopia_ignore = \/b\/\n/s', $ini)], $out . $ini);
    // N2: the same two shares went there before, only without a record: nothing in them loses its copy offsite
    file_put_contents("$data/settings.ini", preg_replace('/(\[share "(?:domains|appdata)"\]\nmode = )snapshot/', '$1kopia', $was));
    $out = $setup("--apply=$tmp/dec.json");
    $ini = (string) @file_get_contents("$data/settings.ini");
    same('later (engine): shares that went offsite before without a record - the first one takes in what is left open too, no rule holds it back',
        [['/Alt/', '/Neu/'], ['/a/', '/b/', '/both/', '/loose/'], false], [$of('domains'), $of('appdata'), str_contains($ini, 'kopia_ignore = /b/')], $out . $ini);
    // N5: … but only to the USB disk so far, and «main» is switched on now: to the cloud for the first time, so as in the first case
    file_put_contents("$data/settings.ini", preg_replace('/(\[share "(?:domains|appdata)"\]\nmode = )snapshot/', '$1kopia', $was));
    file_put_contents("$tmp/dec.json", json_encode(['kopia|enabled' => 'yes'] + $dec));
    $out = $setup("--apply=$tmp/dec.json");
    $ini = (string) @file_get_contents("$data/settings.ini");
    same('later (engine): … only a USB disk took them so far and «offsite» is switched on now - what is left open stays here',
        [['/Alt/'], ['/a/', '/both/', '/loose/'], true, true], [$of('domains'), $of('appdata'), str_contains($ini, 'kopia_ignore = /b/'), preg_match('/^\[kopia\]\n(?:[^\[\n].*\n)*?enabled = yes$/m', $ini) === 1], $out . $ini);
    hardeningRm($tmp);
}

/** W1: what was left open on purpose is no news - no warning after every Apply and every week; after 30 days one word, a single time */
function testSetupLeftOpenQuiet(): void
{
    $tmp = hardeningTmp('left-open');
    foreach (["$tmp/data/unraid-backup/state", "$tmp/data/backup"] as $d) {
        @mkdir($d, 0700, true);
    }
    $note = "$tmp/data/backup/declined.json";
    $keep = fn (array $keys) => file_put_contents($note, json_encode(['v' => 1, 'keys' => (object) $keys]));
    $d = fn (mixed $v) => ['value' => $v, 'time' => 1];
    $lib = escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh');
    $run = function () use ($tmp, $lib): array {
        $out = (string) shell_exec('bash -c ' . escapeshellarg("export UB_DATA=$tmp/data/unraid-backup; source $lib >/dev/null 2>&1; "
            . 'cfg_names() { [[ "$1" == share ]] && echo docs; return 0; }; cfg_has() { return 1; }; cfg() { [[ "$1" == *mode ]] && echo snapshot; return 0; }; is_nextcloud_image() { [[ "$1" == nc ]]; }; ct_db_type() { [[ "$1" == db* ]] && echo postgres; return 0; };'
            . ' inv_locnames() { echo maple; }; share_deleted_left() { return 1; }; share_mode() { echo snapshot; }; share_method() { echo snap; };'
            . ' INV_SHARES=(docs Filme Musik); for s in docs Filme Musik; do INV_METHOD[$s]=snap; INV_ID[$s]="$s:1"; done; DOCKER_KNOWN=(old); DRIFT_IGNORE=();'
            . ' CT_NAMES=(old db1 db2 nc1 vol1); CT_IMAGE=([old]=x [db1]=pg [db2]=pg [nc1]=nc [vol1]=x); CT_VOLUMES=([old]= [db1]= [db2]= [nc1]= [vol1]="v|/v");'
            . ' drift_check_shares; drift_check_containers; for i in "${!DRIFT[@]}"; do c="${DRIFT_CODE[$i]%%$\'\x1f\'*}"; [[ "$c" == share_has_data ]] || echo "${DRIFT[$i]%%|*} $c $(tr "\037" "\n" <<<"${DRIFT_PARAMS[$i]}" | sed -n "s/^name=//p")"; done; echo "warn=$(drift_count warn) $(drift_fingerprint)"') . ' 2>&1');
        return array_values(array_filter(explode("\n", trim($out))));
    };
    @unlink($note);
    $first = $run();
    $want = ['warn share_new Filme', 'warn share_new Musik', 'warn new_database db1', 'warn new_database db2', 'warn new_nextcloud nc1', 'info new_container vol1', 'warn ct_volumes vol1'];
    same('left open: nobody said anything - two new shares, databases, a Nextcloud and a container with volumes warn as before', [$want, 'warn=6'], [array_slice($first, 0, -1), explode(' ', (string) end($first))[0]], implode("\n", $first));
    $keep(['share|Filme|decide_later' => $d('yes'), 'app|pg|decide_later' => $d(['db1']), 'docker|known' => $d(['old', 'nc1', 'vol1']), 'general|keep_logs' => $d('3')]);
    $quiet = $run();
    same('left open: said to stay open (one share, an app with its containers, and by 2.0.3 the list of known ones) - still named, a note; the others warn on',
        [['info share_new Filme', 'warn share_new Musik', 'info new_database db1', 'warn new_database db2', 'info new_nextcloud nc1', 'info new_container vol1', 'info ct_volumes vol1'], 'warn=2'],
        [array_slice($quiet, 0, -1), explode(' ', (string) end($quiet))[0]], implode("\n", $quiet));
    $keep(['share|Filme|decide_later' => $d('yes'), 'share|Musik|mode' => $d('kopia'), 'app|pg|decide_later' => $d(['db1', 'db2', 'nc1', 'vol1'])]);
    $none = $run();
    same('left open: everything new left open - nothing warns: no notification, not after an Apply, not every week', 'warn=0', explode(' ', (string) end($none))[0], implode("\n", $none));
    file_put_contents($note, '{"keys": [1, "x"], "v": 1}');
    same('left open: a file of another shape says nothing', array_slice($first, 0, -1), array_slice($run(), 0, -1));

    // the page: the thing stays in the drift list under its own code - and the reminder, once
    $dir = $GLOBALS['backupDeclineDir'] ?? null;
    $staff = $GLOBALS['agentStaffFile'] ?? null;
    $GLOBALS['backupDeclineDir'] = "$tmp/data/backup";
    $GLOBALS['agentStaffFile'] = "$tmp/staff.json";
    file_put_contents("$tmp/staff.json", json_encode(['hired' => ['backup' => ['since' => 1]]]));
    file_put_contents("$tmp/settings.ini", "[docker]\nknown = old\n[share \"docs\"]\nmode = kopia\n[share \"done\"]\nmode = snapshot\n");
    try {
        $now = 1000 * 86400;
        $ago = fn (int $days, mixed $v = 'yes') => ['value' => $v, 'time' => $now - $days * 86400];
        $sent = [];
        $ok = true;
        $tick = function (int $at) use ($tmp, &$sent, &$ok): array {
            return backupLaterTick($at, ['settings' => "$tmp/settings.ini", 'send' => function (string $s, string $t, string $level) use (&$sent, &$ok): bool { $sent[] = [$t, $level]; return $ok; }]);
        };
        $keep(['share|Filme|decide_later' => $ago(31), 'share|Musik|decide_later' => $ago(29), 'share|done|decide_later' => $ago(40), 'app|pg|decide_later' => $ago(35, ['db1', 'db2']),
            'share|appdata|folders_later' => $ago(33, ['x']), 'general|keep_logs' => $ago(99, '3')]);
        $ok = false;
        same('left open: 30 days on, but Unraid takes no notification - not noted as said', [[], false], [$tick($now), isset(backupDeclined()['share|Filme|decide_later']['told'])]);
        $ok = true;
        $sent = [];
        $a = $tick($now);
        sort($a);
        same('left open: … said once, all of them in one word: not what is open for 29 days, not what is decided meanwhile, no other declined proposal', [['Filme', 'appdata/x', 'pg'], 1, 'normal'], [$a, count($sent), $sent[0][1] ?? null]);
        check('left open: … a friendly sentence with the names, in the office\'s language', str_contains($sent[0][0] ?? '', 'Filme') && str_contains($sent[0][0] ?? '', '30') && !str_contains($sent[0][0] ?? '', '{'), $sent[0][0] ?? '');
        same('left open: … never again for these, not a month later; the one from 29 days then once', [[], ['Musik'], []], [$tick($now + 3600), $tick($now + 32 * 86400), $tick($now + 99 * 86400)]);
        // the second time: the share is gone, a new one of that name left open - its own 30 days, its own word
        backupDeclineUndo('share|Filme|decide_later');
        $all = backupDeclined();
        $all['share|Filme|decide_later'] = ['value' => 'yes', 'time' => $now + 100 * 86400];
        backupDeclineWrite($all);
        same('left open: a second time - left open anew, reminded anew after its own 30 days, once', [[], ['Filme'], []], [$tick($now + 129 * 86400), $tick($now + 131 * 86400), $tick($now + 200 * 86400)]);
        // left open again by a click on an old one: the note begins anew
        backupDecline('share|Musik|decide_later', 'yes');
        check('left open: … said anew by the user - its note begins anew, without the old «told»', !isset(backupDeclined()['share|Musik|decide_later']['told']));
    } finally {
        foreach (['backupDeclineDir' => $dir, 'agentStaffFile' => $staff] as $k => $v) {
            if ($v === null) {
                unset($GLOBALS[$k]);
            } else {
                $GLOBALS[$k] = $v;
            }
        }
        hardeningRm($tmp);
    }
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
        [[['appdata', 1000, []], ['Place', 1000, []], ['domains', 400, ['vm1']], ['docs', 300, []]], 2700, 0, true],
        [$r['outOn']['rows'] ?? null, $r['outOn']['bytes'] ?? null, $r['outOn']['unknown'] ?? null, $r['outOn']['sum'] ?? null]);
    same('first out: … the first thing the dialog before Apply says, each in the list, the sum, how long, the cost, and that there is no choice per target',
        ['callout warn bk-firstout', 'setup.out.title {"n":4}', 4, ['setup.out.title', 'setup.out.sum', 'setup.preset.kopia_time', 'setup.preset.kopia_cost', 'setup.out.keep_all']],
        [$r['outOn']['first'] ?? null, $r['outOn']['title'] ?? null, $r['outOn']['listed'] ?? null, $r['outOn']['said'] ?? null]);
    same('first out: what goes there already is no news; one more share is', [true, null, [['docs', 300]]], [array_key_exists('outSame', $r), $r['outSame'] ?? null, $r['outOne'] ?? null]);
    same('first out: a waiting folder of nobody sent there, and a new VM in a share that goes there already', [['setup.new_vm vmnew', 20], ['appdata/loose', 7]], $r['outMore'] ?? null);
    same('first out: the backup place - what lies in it is said, the flash archive only while there is one', ['Place (setup.out.place_flash)', 'Place (setup.out.place)'], $r['outPlace'] ?? null);
    same('first out: to a partner - each new one with its size, or that it isn\'t measured',
        ['partner.unit_place (partner.apply_new, 1000 B), docs, domains (partner.apply_new, 50 B), Musik (partner.apply_new, setup.out.unmeasured)'], $r['partnerSize'] ?? null);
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
        same('ignore look (page): one rule for 74 shares - the 14 nobody asked about and the 3 not (wholly) read are counted, not passed over', [74, ['setup.ignore.unseen {"n":17']], $r['unseen'] ?? null);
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

/** K24: a USB target without room says so - since when, how much was free, what has no copy there; from the state files alone */
function testBackupTargetFull(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-tfull-' . getmypid();
    $id = 'a1b2c3d4';
    $gb = 1073741824;
    exec('rm -rf ' . escapeshellarg($tmp));
    @mkdir("$tmp/state/target-$id", 0700, true);
    try {
        $t = ['kind' => 'usb', 'mode' => 'files', 'fs_uuid' => 'aaaa-1111', 'folder' => 'Tower', 'ok' => true];
        $unit = fn (string $dir, int $states, ?string $code = null, bool $current = true): array => ['dir' => $dir, 'kind' => 'share', 'name' => 'x', 'current' => $current,
            'last' => ['run' => 'r', 'result' => $code === null ? 'ok' : 'failed', 'code' => $code ?? '', 'value' => ''], 'states' => array_map(fn ($n) => ['seq' => $n, 'run' => 'r', 'source_time' => 1000], array_reverse($states ? range(1, $states) : []))];
        // a night: the target's word in the run's line of the history, as the engine writes it
        $night = fn (int $at, string $result, ?string $why, array $done = [], ?string $free = null, string $of = 'a1b2c3d4'): array => ['run' => "r$at", 'mode' => 'backup', 'result' => 'warnings', 'started' => $at - 500, 'finished' => $at + 5,
            'targets' => [['id' => $of, 'kind' => 'usb', 'result' => $result, 'why' => $why, 'done' => $done, 'finished' => in_array($why, ['absent', 'busy'], true) ? null : $at]],
            'warning_items' => $free === null ? [] : [['code' => 'target_full', 'params' => ['id' => $of, 'name' => 'WD', 'free' => $free]]]];
        $ok = fn (string $n): array => ['name' => $n, 'ok' => true, 'seconds' => 5, 'finished' => 1];
        $history = fn (array $l) => file_put_contents("$tmp/state/history.jsonl", implode('', array_map(fn ($x) => json_encode($x) . "\n", $l)));
        $ask = function (array $res, ?array $states) use ($tmp, $id, $t): ?array {
            $states === null ? @unlink("$tmp/state/target-$id/states.json")
                : file_put_contents("$tmp/state/target-$id/states.json", json_encode($states + ['v' => 1, 'id' => $id, 'fs_uuid' => 'aaaa-1111', 'folder' => 'Tower', 'size' => 3000 * 1073741824]));
            $ctx = ['state' => "$tmp/state"];
            return backupTargetFull($id, $res + ['v' => 1, 'id' => $id], $states === null ? null : backupTargetFiles($id, $t, $res, $ctx), $ctx);
        };
        $some = fn (?array $f, string ...$k): ?array => $f === null ? null : array_map(fn ($x) => $f[$x], $k);
        $full = ['result' => 'failed', 'why' => 'full', 'done' => 0, 'finished' => 4000, 'first_done' => false];
        $units = [$unit('Shares/Media', 3), $unit('Shares/Fotos', 0), $unit('VMs/win', 0), $unit('Shares/Old', 0, null, false)];

        // plain files: two parts never had room; the first night copied, the next three ended full
        $history([$night(1000, 'warnings', null, [$ok('Media')]), $night(2000, 'failed', 'full', [$ok('Media')], '2'), $night(3000, 'failed', 'full', [], '2'), $night(4000, 'failed', 'full', [], '2')]);
        same('target full: plain files - full since the first of the nights in a row, the night before had room; the bytes free as measured, nothing copied, the parts without a copy (none nobody backs up)',
            ['kind' => 'full', 'since' => 2000, 'sure' => true, 'at' => 4000, 'free' => 2 * $gb + 7, 'whole_gb' => false, 'nothing' => true, 'broke' => null, 'units' => [], 'none' => ['Shares/Fotos', 'VMs/win']],
            $ask($full, ['time' => 4000, 'free' => 2 * $gb + 7, 'units' => $units]));
        same('target full: states were deleted there since, clearly more room than that night - not full any more; a little more: still full',
            [null, ['full', 2000]], [$ask($full, ['time' => 9000, 'free' => 400 * $gb, 'units' => $units]), $some($ask($full, ['time' => 9000, 'free' => 3 * $gb, 'units' => $units]), 'kind', 'since')]);
        $history([$night(1000, 'warnings', null, [$ok('Media')]), $night(2000, 'failed', 'full', [], '2'), $night(3000, 'skipped', 'absent'), $night(3500, 'aborted', null)]);
        same('target full: a night without the disk, one stopped before it - full as before, since then',
            [['full', 2000, true, 2000, true], ['full', 2000, 2000]], [$some($ask(['result' => 'skipped', 'why' => 'absent', 'done' => 0, 'finished' => 3000], ['time' => 2000, 'free' => 2 * $gb, 'units' => $units]), 'kind', 'since', 'sure', 'at', 'nothing'),
                $some($ask(['result' => 'aborted', 'why' => null, 'done' => 0, 'finished' => 3500], ['time' => 2000, 'free' => 2 * $gb, 'units' => $units]), 'kind', 'since', 'at')]);
        same('target full: the last night copied all of it - nothing said, whatever was before', null, $ask(['result' => 'ok', 'why' => null, 'done' => 3, 'finished' => 4000], ['time' => 4000, 'free' => 2 * $gb, 'units' => [$unit('Shares/Media', 3)]]));
        same('target full: one part alone no longer fits, the others go on - «tight», that part named',
            ['tight', null, ['Shares/Fotos'], ['Shares/Fotos']], $some($ask(['result' => 'warnings', 'why' => null, 'done' => 2, 'finished' => 4000], ['time' => 4000, 'free' => 90 * $gb, 'units' => [$unit('Shares/Media', 3), $unit('Shares/Fotos', 0, 'no_room')]]), 'kind', 'since', 'units', 'none'));

        // Kopia on a USB disk: the last source is where the room ran out, the free space only from its message
        $bad = ['name' => 'media', 'ok' => false, 'seconds' => 5, 'finished' => 1];
        $history([$night(2000, 'failed', 'full', [['name' => 'flash', 'ok' => false, 'seconds' => 1, 'finished' => 1], $ok('appdata'), $bad], '148')]);
        same('target full: Kopia - full at its first run ever, the source it ran out at, the whole GB its message had',
            ['kind' => 'full', 'since' => 2000, 'sure' => true, 'at' => 2000, 'free' => 148 * $gb, 'whole_gb' => true, 'nothing' => false, 'broke' => 'media', 'units' => [], 'none' => []],
            $ask(['result' => 'failed', 'why' => 'full', 'done' => 1, 'finished' => 2000], null));
        $history([$night(2000, 'skipped', 'full')]);
        same('target full: Kopia, left out as full, no message kept - how much was free is not known, never a number', ['full', 2000, null, null, true],
            $some($ask(['result' => 'skipped', 'why' => 'full', 'done' => 0, 'finished' => 2000], null), 'kind', 'since', 'free', 'broke', 'nothing'));
        $history(array_map(fn ($n) => $night(1000 + $n, 'failed', 'full'), range(1, BACKUP_HISTORY_KEPT)));
        same('target full: every line kept is a full one - since then at least', [1001, false], $some($ask(['result' => 'failed', 'why' => 'full', 'done' => 0, 'finished' => 1000 + BACKUP_HISTORY_KEPT], null), 'since', 'sure'));
        $history([$night(2000, 'failed', 'full', [], '9', '0badc0de')]);
        file_put_contents("$tmp/state/history.jsonl", "not json $id\n{\"targets\":\"$id\"}\n", FILE_APPEND);
        same('target full: the run going on ended full just now, not in the history yet; another target\'s night and broken lines say nothing', [4000, 4000, null], $some($ask($full, null), 'since', 'at', 'free'));
        // the page's row has it
        file_put_contents("$tmp/state/target-$id/result.json", json_encode($full + ['v' => 1, 'id' => $id]));
        file_put_contents("$tmp/targets.ini", "[target \"$id\"]\nname = WD\nkind = usb\nmode = kopia\nfs_uuid = aaaa-1111\nfolder = Tower\ncreated = 2026-12-01\n");
        $rows = array_column(backupTargetsState(['state' => "$tmp/state", 'targets_file' => "$tmp/targets.ini", 'locks' => '']), null, 'id');
        same('target full: the target\'s row on his page carries it', ['full', 4000], $some($rows[$id]['full'] ?? null, 'kind', 'since'));
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/** K23: a new thing has two answers beside its proposal - no for good makes it no longer new, decide later leaves it open; what is backed up already stays as it is */
function testSetupNoForGood(): void
{
    $r = setupOpenPage();
    if (!$r) {
        return;
    }
    $n = $r['no'] ?? [];
    $two = ['setup.no', 'setup.later_go'];
    same('no for good: every new thing has both answers - an app, a VM, a share, a folder of nobody; the folder of a new app goes with that app; what they mean is written above',
        [[$two, $two, $two, $two, []], ['setup.apply_group_new {"n":7}', 'setup.answers {"no":"setup.no","later":"setup.later_go"}']], [$n['before'] ?? null, $n['said'] ?? null]);
    same('no for good: an app and a folder - known and left out, no dump, a rule for each folder, none recorded; the VM and the shares as proposed, nothing remembered besides',
        [['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'], ['newapp', 'newdb'], ['newapp', 'newdb'], '', ['/kopia/', '/newapp/', '/newdb/', '/loose/'], ['/c1/', '/c2/', '/c3/'], ['snapshot', 'none', ''], [], []],
        [$n['two']['sent']['known'] ?? null, $n['two']['sent']['skip'] ?? null, $n['two']['sent']['run'] ?? null, $n['two']['sent']['dump'] ?? null, $n['two']['sent']['ignore'] ?? null, $n['two']['sent']['folders'] ?? null,
         $n['two']['sent']['vm'] ?? null, $n['two']['kept'] ?? null, $n['two']['unsaid'] ?? null]);
    same('no for good: … in a group of their own, each in its own words: the app is off and its files stay in the snapshot, the folder stays local - never «not backed up» there',
        [['setup.new_app stack', 'no', 'setup.no_in_snap'], ['appdata/loose', 'no', 'setup.waiting_local'], 'setup.apply_group_no {"n":4}', ['setup.later_take', 'setup.later_go']],
        [$n['two']['rows'][1] ?? null, $n['two']['rows'][6] ?? null, $n['two']['said'][2] ?? null, $n['two']['answers'] ?? null]);
    same('no for good: … taken back - exactly as proposed before', true, $n['back'] ?? null);
    same('no for good: to all at once - every one of the seven, the VM off, both shares not backed up', [array_fill(0, 7, 'no'), ['off', 'none', ''], ['off', 'off'], ['setup.answers {"no":"setup.no","later":"setup.later_go"}', 'setup.apply_group_no {"n":7}']],
        [$n['all']['rows'] ?? null, $n['all']['sent']['vm'] ?? null, [$n['all']['sent']['Filme'] ?? null, $n['all']['sent']['Musik'] ?? null], $n['all']['said'] ?? null]);
    same('no for good: what was backed up before stays word for word - the shares, the apps\' and the VM\'s own copies, the dump', [true, true], [count($n['old'] ?? []) === 2, ($n['old'][0] ?? 0) === ($n['old'][1] ?? 1)]);
    same('no for good: once applied - nothing new, nothing proposed again', [0, []], $n['after'] ?? null);
    same('no for good: left open before, then no - the note goes; no, then decide later - it is open again, nothing of it is sent',
        [['no', 'no'], ['app|stack|decide_later', 'share|Filme|decide_later'], [['setup.new_vm vmnew', 'later', '']], true, false],
        [array_column($n['fromLater']['rows'] ?? [], 1), array_values(array_diff($n['fromLater']['kept'] ?? [], ['share|appdata|folders_later'])), $n['toLater']['rows'] ?? null,
         in_array('vm|vmnew|decide_later', $n['toLater']['kept'] ?? [], true), (bool) preg_grep('/vmnew/', $n['toLater']['keys'] ?? ['vmnew'])]);
    same('no for good: «decide later» stored by 2.0.4 stays open - never turned into a no', [['setup.new_app stack', 'appdata/newapp', 'appdata/newdb', 'appdata/loose'], ['kopia', 'c1', 'c2', 'c3'], ['/kopia/']],
        [$n['stored']['rows'] ?? null, $n['stored']['known'] ?? null, $n['stored']['ignore'] ?? null]);
    same('no for good: one more container of an app that is backed up - only «decide later», a no would take the whole app out; not even «to all» does; of an app that is off: both',
        [['setup.later_go'], 'yes', $two, ['c1', 'c1x']], $n['member'] ?? null);
    $e = $n['every'] ?? [];
    $open = ['app|stack|decide_later', 'flash|mode', 'share|appdata|folders_later', 'vm|vmnew|decide_later'];
    same('no to all: the dialog has it over what is taken in and over what was left open - that one answers the open ones alone', [2, ['no', 'no', 'take', 'take', 'no', 'no', 'no'], ['flash|mode']],
        [$e['buttons'] ?? null, array_column($e['left'] ?? [], 1), $e['leftNotes'] ?? null]);
    same('no to all: over the steps, without a change made first - how many wait (what is open too), none over the apps while only one is new; then that all have a no', ['setup.new_wait {"n":5} setup.no_all', false, array_fill(0, 7, 'no'), 'setup.new_no {"n":5,"review":"setup.review"}'],
        [$e['head'] ?? null, $e['apps'] ?? null, $e['all'] ?? null, $e['after'] ?? null]);
    same('no to all: what is backed up stays word for word, an app with one more container too', [$n['old'][0] ?? 0, 'yes'], [$e['old'] ?? 1, $e['member'] ?? null]);
    same('no to all: «Discard» - what was open is open again, the draft as before', [['setup.new_vm vmnew', 'setup.new_app stack', 'appdata/newapp', 'appdata/newdb', 'appdata/loose'], $open, true], $e['back'] ?? null);
    same('no for good: one click on «off», then «Discard» - open as before; what was left open since stays beside it', [array_slice($open, 0, 3), $open, ['app|stack|decide_later', 'flash|mode', 'share|Musik|decide_later', 'share|appdata|folders_later', 'vm|vmnew|decide_later']],
        [$e['one'] ?? null, $e['oneBack'] ?? null, $e['both'] ?? null]);
    // the second review of 2.1.2
    same('no to all: until Apply the server hears nothing - not at one click, not at «to all»; Apply carries the answers', [[0, ['vm|vmnew|decide_later' => null]], [0, ['vm|vmnew|decide_later' => null, 'app|stack|decide_later' => null, 'share|appdata|folders_later' => null]]],
        [$e['single'] ?? null, $e['quiet'] ?? null]);
    same('no to all: a new plan meanwhile opens nothing again; «Discard» - every note as it was, with its day and reminder', [['no', ['vm|vmnew|decide_later']], true], [$e['over'] ?? null, $e['asWas'] ?? null]);
    same('no for good: left open again after all - the old note stands, nothing sent; a new one is told at once', [[['setup_decline', 'share|Musik|decide_later']], [], 9], $e['again'] ?? null);
    same('no to all: what was set by hand is neither counted nor touched', [[['share:Filme', 'vm:vmnew'], 2, 'setup.new_wait {"n":3} setup.no_all'], [['share:Filme', 'vm:vmnew'], 2, 'kopia', 'off']], [$e['hand'] ?? null, $e['handKept'] ?? null]);
    same('no to all: a new share whose level was that of the VMs in it is not by hand - it is answered too', [['vm:vmnew', true, false], ['vm:vmtwo', true, false], ['share:Spiele', true, false]], $e['follows'] ?? null);
    // the agent: dropped only once the engine wrote the Apply, shortened with its day and reminder, one made anew since stays
    $was = $GLOBALS['backupDeclineDir'] ?? null;
    $GLOBALS['backupDeclineDir'] = $dir = hardeningTmp('answered');
    $notes = ['app|stack|decide_later' => ['value' => ['newapp'], 'time' => 5, 'told' => 7], 'share|appdata|folders_later' => ['value' => ['a', 'b'], 'time' => 5, 'told' => 7], 'vm|x|decide_later' => ['value' => 'yes', 'time' => time() + 50]];
    $answers = ['app|stack|decide_later' => null, 'share|appdata|folders_later' => ['b', 'zz'], 'vm|x|decide_later' => null, 'notice|partner_left' => null, 'bad key' => null];
    $after = function (array $status) use ($notes, $answers): array {
        backupDeclineWrite($notes);
        backupPlaceLocalAsk([], backupAnsweredOk($answers));
        backupPlaceLocalSettle($status + ['running' => false, 'mode' => 'apply', 'started' => time() + 1]);
        return backupDeclined();
    };
    try {
        same('no to all: the agent - refused or still running: every note as before; written: gone, a list shortened', [$notes, $notes, ['share|appdata|folders_later' => ['value' => ['b'], 'time' => 5, 'told' => 7], 'vm|x|decide_later' => $notes['vm|x|decide_later']]],
            [$after(['result' => 'failed', 'written' => false]), $after(['running' => true, 'result' => '', 'written' => false]), $after(['result' => 'ok', 'written' => true])]);
    } finally {
        hardeningRm($dir);
        if ($was === null) {
            unset($GLOBALS['backupDeclineDir']);
        } else {
            $GLOBALS['backupDeclineDir'] = $was;
        }
    }
    same('no for good: an ordinary proposal keeps «Leave out»; what is open is listed as open, not as declined', [['setup.decline'], ['setup.left_open {"n":1}', 'setup.declined {"n":1}']], [$n['ordinary'] ?? null, $n['declined'] ?? null]);
}

/** K23: of what waits, the agent tells what was left open on purpose - the overview asks loudly only for the rest */
function testBackupWaitingOpen(): void
{
    $tmp = hardeningTmp('waiting-open');
    file_put_contents("$tmp/new-local.json", json_encode(['folders' => array_map(fn ($f) => ['share' => 'appdata', 'folder' => $f], ['pg', 'both', 'loose', 'other', 'solo']) + [9 => ['share' => 'domains', 'folder' => 'vmnew']]]));
    $s = ['general' => ['server' => ['T']], 'docker' => ['known' => ['old']], 'kopia' => ['enabled' => ['yes'], 'container' => ['kopia']], 'share|docs' => ['mode' => ['kopia']],
        'share|appdata' => ['mode' => ['kopia'], 'kopia_known' => ['/old/']], 'share|domains' => ['mode' => ['kopia'], 'kopia_known' => ['/x/']]];
    $plan = ['containers' => [['name' => 'db1', 'binds' => [['share' => 'appdata', 'path' => 'pg/data'], ['share' => 'appdata', 'path' => 'both']]], ['name' => 'solo', 'binds' => [['share' => 'appdata', 'path' => 'solo'], ['share' => 'appdata', 'path' => 'both']]]],
        'vms' => [['name' => 'vmnew', 'disks' => [['share' => 'domains', 'source' => '/mnt/user/domains/vmnew/a.img']]], 'odd']];
    $cts = ['old' => 'stackold', 'more' => 'stackold', 'db1' => 'pg', 'db2' => 'pg', 'solo' => '', 'kopia' => ''];
    $vms = [['name' => 'vmnew', 'configured' => false], ['name' => 'vm2', 'configured' => false]];
    $y = fn (mixed $v = 'yes') => ['value' => $v, 'time' => 1];
    $ask = fn (array $declined, ?array $c = null, ?string $docker = 'up'): array => backupWaiting($s, $vms, $c ?? $cts, "$tmp/new-local.json", ['appdata' => ['docker'], 'domains' => ['vm']], fn () => true, $docker, $declined, $plan);
    $none = ['folders' => [], 'with' => [], 'apps' => [], 'vms' => [], 'shares' => []];
    $w = $ask([]);
    same('waiting: nobody said anything - all of it asked about, none open', [6, ['pg', 'solo'], ['vmnew', 'vm2'], $none], [count($w['folders']), $w['apps'], $w['vms'], $w['open'] ?? null]);
    $w = $ask(['app|pg|decide_later' => $y(['db1', 'db2']), 'vm|vmnew|decide_later' => $y(), 'share|Filme|decide_later' => $y(), 'share|docs|decide_later' => $y(), 'share|appdata|folders_later' => $y(['loose', 'gone']), 'app|stackold|decide_later' => $y(['more'])]);
    same('waiting: left open - the app and its folder (one another app uses too is still asked about), the VM and its folder, a folder of nobody, a new share (one settings.ini knows is decided), the new container of a known app by its name',
        ['folders' => ['appdata/loose'], 'with' => ['appdata/pg', 'domains/vmnew'], 'apps' => ['more', 'pg'], 'vms' => ['vmnew'], 'shares' => ['Filme']], (function () use ($w) { $o = $w['open'] ?? []; if (isset($o['apps'])) { sort($o['apps']); } return $o; })());
    same('waiting: … the lists themselves stay whole, for a page that doesn\'t know «open»', [6, ['pg', 'solo']], [count($w['folders']), $w['apps']]);
    same('waiting: one more new container of that app - asked about again, its folder with it', $none, $ask(['app|pg|decide_later' => $y(['db1'])])['open'] ?? null);
    same('waiting: 2.0.3\'s list of known containers left out - open the same way', [['pg'], ['appdata/pg']], (fn ($o) => [$o['apps'] ?? null, $o['with'] ?? null])($ask(['docker|known' => $y(['old', 'db1', 'db2'])])['open'] ?? []));
    same('waiting: Docker not running - the folder of an app left open is no question either', ['appdata/pg'], $ask(['app|pg|decide_later' => $y(['db1', 'db2'])], [], 'off')['open']['with'] ?? null);
    exec('rm -rf ' . escapeshellarg($tmp));
}
