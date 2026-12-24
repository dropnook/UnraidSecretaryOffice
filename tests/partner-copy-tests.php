<?php
declare(strict_types=1);

/*
 * What a partner's copy lacks, its earlier copies, how full it is, Kopia's cache on its way there (2.0.2). The engine's side:
 * testBackupPartnerPhase in run.php.
 */

/** RT1: a dataset inside a unit stays here - said by what the engine sent (partner.left_out), on every desk by the same place */
function testPartnerCopyLacks(): void
{
    $tmp = hardeningTmp('partner-lacks');
    @mkdir("$tmp/state", 0700, true);
    $id = 'a1b2c3d4';
    file_put_contents("$tmp/settings.ini", "[general]\ndumps_share = UnraidSecretaryOffice\n[partner \"$id\"]\nname = Vault\naddress = 10.0.0.9\n"
        . "[share \"Archiv\"]\nmode = snapshot\npartner = $id\n[share \"appdata\"]\nmode = snapshot\npartner = $id\n[share \"domains\"]\nmode = snapshot\npartner = $id\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n"
        . "[app \"Jellyfin\"]\nfolder = appdata/jellyfin\npartner = $id\n[vm \"Win\"]\nmode = snapshot\n");
    $s = backupReadSettings("$tmp/settings.ini");
    $done = fn (string $unit): array => ['id' => $id, 'unit' => $unit, 'snap' => 'uso-backup-20261008-0200', 'from' => null, 'bytes' => 1, 'seconds' => 1];
    $left = [['id' => $id, 'unit' => 'share:Archiv', 'dataset' => 'cache/Archiv/Fotos', 'folder' => 'Fotos'],
             ['id' => $id, 'unit' => 'app:Jellyfin', 'dataset' => 'cache/appdata/jellyfin/data', 'folder' => 'jellyfin/data'],
             ['id' => $id, 'unit' => 'share:domains', 'dataset' => 'cache/domains/Win', 'folder' => 'Win', 'owner' => 'vm:Win'],
             ['id' => $id, 'unit' => 'share:Musik', 'dataset' => 'cache/Musik/x', 'folder' => 'x'],            // not among what went
             ['id' => $id, 'unit' => 'share:Archiv', 'dataset' => "cache/Archiv/\x07", 'folder' => 'y'], ['id' => 'zz'], 'odd'];
    $block = ['partners' => [['id' => $id, 'name' => 'Vault']], 'done' => array_map($done, ['share:Archiv', 'app:Jellyfin', 'share:appdata', 'share:domains']), 'skipped' => [], 'failed' => [], 'left_out' => $left];
    $run = backupPartnerRun($block)[0] ?? [];
    same('partner lacks: a run says per partner what stayed here of what went - as <share>/<folder>, with its owner; nothing of a unit that did not go, nothing out of shape',
        [['share:Archiv', 'Archiv/Fotos', null], ['app:Jellyfin', 'appdata/jellyfin/data', null], ['share:domains', 'domains/Win', 'vm:Win']], array_map('array_values', $run['left'] ?? []));
    same('partner lacks: an older engine names none', [], backupPartnerRun(array_diff_key($block, ['left_out' => 1]))[0]['left'] ?? null);
    same('partner lacks: a dataset mounted elsewhere than it is called - the unit\'s share with the folder', 'Archiv/Fotos', backupLeftPath('share:Archiv', 'pool2/pics', 'Fotos'));

    $line = fn (string $r, int $t, array $p): string => json_encode(['run' => $r, 'started' => $t, 'finished' => $t + 9, 'result' => 'ok', 'kopia' => ['done' => []], 'partner' => $p]) . "\n";
    file_put_contents("$tmp/state/history.jsonl", $line('20261008-0200', 1000, $block)
        . $line('20261009-0200', 2000, ['partners' => $block['partners'], 'done' => [], 'skipped' => [['id' => $id, 'unit' => 'share:Archiv', 'why' => 'unreachable']], 'failed' => []]));
    $truth = backupTruth($tmp);
    $truth['children'] = ['Archiv/Fotos', 'appdata/jellyfin', 'appdata/jellyfin/data', 'domains/Win'];
    same('partner lacks: a later try that failed changes nothing of what the copy there is without', [false, ['Archiv/Fotos']],
        [$truth['partner'][$id]['share:Archiv']['ok'] ?? null, $truth['partner'][$id]['share:Archiv']['left'] ?? null]);
    check('partner lacks: a unit that went whole carries no such key', !array_key_exists('left', $truth['partner'][$id]['share:appdata'] ?? ['left' => 1]));
    $truth['partner'][$id]['share:Archiv']['ok'] = true;
    $lacks = fn (string $path): mixed => backupProtectionInfo($path, $s, [], $truth)['lacks'] ?? null;
    same('partner lacks: the share, seen from its top; a folder beside it says nothing; the folder itself is not at the partner at all',
        [[['name' => 'Vault', 'list' => ['Fotos']]], null, []],
        [$lacks('/mnt/user/Archiv'), $lacks('/mnt/user/Archiv/Briefe'), backupProtectionInfo('/mnt/user/Archiv/Fotos', $s, [], $truth)['partners']]);
    same('partner lacks: an app\'s own dataset, seen from its folder; its share does not repeat it', [[['name' => 'Vault', 'list' => ['data']]], null],
        [$lacks('/mnt/user/appdata/jellyfin'), $lacks('/mnt/user/appdata')]);
    same('partner lacks: the short form a state file carries has it; none without', [['name' => 'Vault', 'list' => ['Fotos']], false],
        [backupProtectionNote(backupProtectionInfo('/mnt/user/Archiv', $s, [], $truth))['lacks'][0] ?? null, array_key_exists('lacks', backupProtectionNote(backupProtectionInfo('/mnt/user/appdata', $s, [], $truth)) ?? [])]);
    $rows = backupProtectionRows($s, [['name' => 'Archiv']], [], [['name' => 'Jellyfin', 'folder' => 'Jellyfin', 'dirs' => ['appdata/jellyfin']]], $truth, []);
    same('partner lacks: the rows of «Is everything protected?» - the share\'s and the app\'s', [['Fotos'], ['data']], [$rows['share:Archiv']['lacks'][0]['list'] ?? null, $rows['app:Jellyfin']['lacks'][0]['list'] ?? null]);

    // the overview's callout: new until «I know, thanks»; a dataset that comes later speaks up again
    $say = fn (array $known = [], array $ended = []): ?array => backupPartnerLeft($s, $truth, $known, $ended);
    same('partner lacks: the callout - per partner what is missing, and who could go there itself', [['Vault', ['Archiv/Fotos', 'domains/Win', 'appdata/jellyfin/data'], ['vm:Win']]],
        array_map(fn ($g) => [$g['name'], $g['list'], $g['owned']], $say()['partners'] ?? []));
    $keys = $say()['partners'][0]['keys'];
    same('partner lacks: … known - nothing; one of them new again - only that one; the pair ended - nothing', [null, ['Archiv/Fotos'], null],
        [$say($keys), $say(array_slice($keys, 1))['partners'][0]['list'] ?? null, $say([], [$id])]);
    check('partner lacks: … its keys fit the declined list as every version since 1.60.1 reads it', preg_match(BACKUP_DECLINE_KEY, 'notice|partner_left') === 1 && backupDeclineValueOk($keys));
    hardeningRm($tmp);
}

/** M11 and F26: what the copies take at the partner, by its own word and when; Kopia's own cache among them */
function testPartnerCopySpace(): void
{
    $id = 'a1b2c3d4';
    $entry = fn (array $quota, mixed $time = 1700): array => ['status' => ['quota' => $quota, 'pool' => ['free_bytes' => 7]], 'status_time' => $time];
    same('partner space: its numbers as of when; no limit; an older door without aside', [
        ['used' => 39, 'quota' => 40, 'aside' => 5, 'free' => 7, 'time' => 1700], ['used' => 39, 'quota' => null, 'aside' => null, 'free' => 7, 'time' => 1700]],
        [backupPartnerSpace($entry(['bytes' => 40, 'used_bytes' => 39, 'aside_bytes' => 5])), backupPartnerSpace($entry(['bytes' => null, 'used_bytes' => 39]))]);
    same('partner space: never answered, no time, nonsense - nothing claimed', [null, null, null, null],
        [backupPartnerSpace(null), backupPartnerSpace($entry(['used_bytes' => 1], null)), backupPartnerSpace($entry(['used_bytes' => '39', 'bytes' => 40])), backupPartnerSpace(['status' => 'x', 'status_time' => 1])]);
    $tmp = hardeningTmp('partner-space');
    file_put_contents("$tmp/s.ini", "[kopia]\ncontainer = kopia\n[partner \"$id\"]\nname = Vault\naddress = 10.0.0.9\n[share \"appdata\"]\nmode = snapshot\npartner = $id\n[share \"local\"]\nmode = snapshot\n");
    $s = backupReadSettings("$tmp/s.ini");
    $p = backupPartners($s, [], null, ['ended' => [], 'empty' => []], [], ['pairs' => [$id => $entry(['bytes' => 40, 'used_bytes' => 39])]]);
    same('partner space: on the partner\'s row', 39, $p[0]['space']['used'] ?? null);

    $truth = ['partner' => [$id => ['share:appdata' => ['ok' => true, 'why' => '', 'code' => '', 'time' => 1]]], 'children' => []];
    $ct = fn (string $src, ?string $env = '/cache', string $dst = '/cache'): array => ['Config' => ['Env' => $env === null ? ['TZ=UTC'] : ["KOPIA_CACHE_DIRECTORY=$env"]], 'Mounts' => [['Source' => '/mnt/user/appdata/kopia', 'Destination' => '/config'], ['Source' => $src, 'Destination' => $dst]]];
    $look = fn (array $inspect, ?int $bytes = 9 << 30, array $asleep = [], ?array $t = null): ?array => backupKopiaCache($s, $t ?? $truth, fn () => $inspect, fn () => $bytes, $asleep);
    same('kopia cache: in a share that goes to a partner - which folder, how big, whose, from which container',
        ['path' => 'appdata/kopia/cache', 'bytes' => 9 << 30, 'container' => 'kopia', 'target' => '/cache', 'partners' => ['Vault']], $look($ct('/mnt/user/appdata/kopia/cache')));
    same('kopia cache: the official image without the variable said', '/app/cache', $look($ct('/mnt/cache/appdata/kopia/cache', null, '/app/cache'))['target'] ?? null);
    same('kopia cache: nothing to say - in a share that stays here, a dataset of its own, small, not measurable, the share not there yet', [null, null, null, null, null],
        [$look($ct('/mnt/user/local/kopia-cache')), $look($ct('/mnt/user/appdata/kopia/cache'), 9 << 30, [], ['children' => ['appdata/kopia/cache']] + $truth), $look($ct('/mnt/user/appdata/kopia/cache'), 1000), $look($ct('/mnt/user/appdata/kopia/cache'), null),
         $look($ct('/mnt/user/appdata/kopia/cache'), 9 << 30, [], ['partner' => []] + $truth)]);
    hardeningRm($tmp);
}

/** M11: right after a backup that sent to a partner the partners are asked anew - once per run, not only every quarter of an hour */
function testPartnerAskedAfterRun(): void
{
    $keep = $GLOBALS['ctPartnerRun'] ?? null;
    $file = BACKUP_DATA_DIR . '/state/last-run.json';
    $state = partnerDir() . '/state.json';
    $was = [@file_get_contents($file), @file_get_contents($state)];
    @mkdir(dirname($file), 0700, true);
    @mkdir(dirname($state), 0700, true);
    $now = time();
    $put = function (?array $partner, int $runAt, int $askedAt) use ($file, $state): bool {
        unset($GLOBALS['ctPartnerRun']);
        file_put_contents($file, json_encode(['run' => 'x', 'partner' => $partner]));
        file_put_contents($state, '{"pairs":{}}');
        touch($file, $runAt);
        touch($state, $askedAt);
        return caretakerPartnersSent();
    };
    same('partner asked after a run: it sent and ended after the last answer; asked since; a run without partners', [true, false, false],
        [$put(['partners' => []], $now, $now - 300), $put(['partners' => []], $now - 300, $now), $put(null, $now, $now - 300)]);
    $put(['partners' => []], $now, $now - 300);
    $GLOBALS['ctPartnerRun']['sent'] = false;           // as the tick leaves it once the look was started
    same('partner asked after a run: … once per run, also when the look could not write its answer', false, caretakerPartnersSent());
    foreach ([$file => $was[0], $state => $was[1]] as $f => $text) {
        $text === false ? @unlink($f) : file_put_contents($f, $text);
    }
    $GLOBALS['ctPartnerRun'] = $keep;
    if ($keep === null) {
        unset($GLOBALS['ctPartnerRun']);
    }
}

/** RT12: what a door says of its earlier copies is foreign data */
function testPartnerOldList(): void
{
    $ok = ['unit' => 'share:Archiv', 'stamp' => '20261223-0331', 'time' => 1798000000, 'bytes' => 5];
    same('partner old list: an older door says nothing - not known, never «none»', [null, null, []], [partnerOldList(null), partnerOldList(['x' => 1]), partnerOldList([])]);
    same('partner old list: only entries in exactly their shape, each once, the newest first', [['20261224-0100-2', 'place'], ['20261223-0331', 'share:Archiv']],
        array_map(fn ($o) => [$o['stamp'], $o['unit']], partnerOldList([$ok, $ok, ['unit' => 'place', 'stamp' => '20261224-0100-2'], ['unit' => '../../etc', 'stamp' => '20261223-0331'],
            ['unit' => 'share:a', 'stamp' => '20261223-0331/../x'], ['unit' => 'share:a', 'stamp' => "20261223-0331\n"], ['unit' => 'share:a'], 'x', ['unit' => ['share:a'], 'stamp' => 1]]) ?? []));
    $t = partnerOldList([['unit' => 'place', 'stamp' => '20261223-0331', 'time' => 'soon', 'bytes' => -1]])[0] ?? [];
    same('partner old list: no sane time - the stamp\'s own; no sane size - not known', ['20261223-0331', null], [date('Ymd-Hi', (int) ($t['time'] ?? 0)), $t['bytes'] ?? null]);
    same('partner old list: never more than a pair may keep', PARTNER_UNITS_MAX, count(partnerOldList(array_map(fn ($i) => ['unit' => "share:s$i", 'stamp' => '20261223-0331'], range(1, 200))) ?? []));
}

/** RT12 between two offices: the door names its earlier copies, Mr. Restori shows them and brings one back like any other */
function testRestorePartnerOld(): void
{
    if (posix_geteuid() !== 0) {
        check('restore partner old: root only — not run here', true);
        return;
    }
    $tmp = hardeningTmp('restore-partner-old');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [$A, $B, $id] = restorePartnerTestPair($tmp);
    $as = fn (string $code) => partnerTestAs($A, $A['pre'] . $code);
    $pd = 'vault/' . PARTNER_PARENT . "/$id";
    $old = '20261005-0331';
    $good = 'uso-backup-20261004-0200';
    $zb = json_decode((string) file_get_contents("$B[bin]/zfs.json"), true);
    foreach (["$pd/share-appdata.old-$old" => [$good, 1791100000], "$pd/place.old-$old" => [$good, 1791100001], "$pd/vm-Debian_VM.old-$old" => [$good, 1791100002], "$pd/odd.old-$old" => [$good, 1]] as $ds => [$s, $c]) {
        $zb['ds'][$ds] = ['used' => 700];
        $zb['snaps']["$ds@$s"] = ['userrefs' => 0, 'used' => 10, 'written' => 10, 'creation' => $c];
    }
    file_put_contents("$B[bin]/zfs.json", json_encode($zb));

    // ---- the door
    $door = fn (string $cmd): array => partnerTestDoor($B, $cmd, '', $id);
    $r = $door('list')['out'][0] ?? [];
    same('door old: `list` alone names its earlier copies beside the units - unit, stamp, when, how big, never a dataset; a name of no unit left out',
        [['place', 'share:appdata', 'vm:Debian_VM'], [['place', $old, 710], ['share:appdata', $old, 710], ['vm:Debian_VM', $old, 710]], ['bytes', 'stamp', 'time', 'unit']],
        [$r['units'] ?? null, array_map(fn ($a) => [$a['unit'], $a['stamp'], $a['bytes']], $r['aside'] ?? []), (function (array $k): array { sort($k); return $k; })(array_keys($r['aside'][0] ?? []))]);
    same('door old: such a copy is listed like a unit - also the backup place\'s', [[$good], [$good]],
        [array_column($door("list share:appdata.old-$old")['out'][0]['snaps'] ?? [], 'name'), array_column($door("list place.old-$old")['out'][0]['snaps'] ?? [], 'name')]);
    same('door old: reading only - nothing is received into the place\'s, no resume of it; a stamp out of shape is no unit', ['bad_unit', 'bad_unit', 'bad_unit'],
        [$door("recv place.old-$old uso-backup-20261009-0200")['err'][0]['why'] ?? null, $door("resume place.old-$old")['out'][0]['why'] ?? null, $door('list place.old-2026-0331')['out'][0]['why'] ?? null]);

    // ---- the look: only a door that knows the bare `list` is asked it
    $asked = fn (): array => array_values(array_filter(array_map(fn ($c) => $c[0] === 'ssh' ? (string) end($c) : '', partnerTestCalls($A['bin'])), fn ($w) => str_starts_with($w, 'list')));
    partnerTestCalls($A['bin']);
    $as('rspLookJob([]); return true;');
    same('restore old: a partner whose version isn\'t known (or before 1.75) is not asked - known units only, nothing claimed', [['list place', 'list share:appdata', 'list vm:Debian_VM'], false, null],
        [$asked(), $as('return rspState();')[0]['old_known'] ?? null, $as('return rspHeld("' . $id . '");')['old'] ?? null]);
    partnerWritePrivate("$A[data]/partner/state.json", ['pairs' => [$id => ['answer' => ['v' => '2.0.2', 'array' => 'started'], 'status' => ['quota' => ['aside_bytes' => 2100]]]]]);
    $as('rspLookJob([]); return true;');
    $st = $as('return rspState();')[0] ?? [];
    $unit = fn (array $st, string $u): array => array_column($st['units'] ?? [], null, 'unit')[$u] ?? [];
    same('restore old: his state - the unit with its earlier copy: when, how big, its moments', [true, 1, $old, 710, [$good]],
        [$st['old_known'] ?? null, count($unit($st, 'share:appdata')['old'] ?? []), $unit($st, 'share:appdata')['old'][0]['stamp'] ?? null, $unit($st, 'share:appdata')['old'][0]['bytes'] ?? null,
         array_column($unit($st, 'share:appdata')['old'][0]['snaps'] ?? [], 'name')]);
    same('restore old: … its newest moment is still the newest copy\'s; the row\'s chip says how many earlier copies there are', [1791336000, ['n' => 1, 'newest' => 1791100000]],
        [$unit($st, 'share:appdata')['newest'] ?? null, $as('return rspChips(rspState(), ["appdata"]);')[0]['old'] ?? null]);
    // out of reach afterwards: what was known stays, «as of»
    $t = (string) file_get_contents("$A[bin]/targets.json");
    file_put_contents("$A[bin]/targets.json", '{}');
    $as('rspLookJob([]); return true;');
    same('restore old: out of reach - what was known stays', [false, $old], [$as('return rspState();')[0]['reachable'] ?? null, $unit($as('return rspState();')[0] ?? [], 'share:appdata')['old'][0]['stamp'] ?? null]);
    file_put_contents("$A[bin]/targets.json", $t);
    $as('rspLookJob([]); return true;');

    // ---- the plan and the pull
    $stamp = gmdate('Ymd-His', time() - 3600);
    $req = fn (string $unit, string $snap, string $more): string => '["kind" => "partner", "pair" => "' . $id . '", "unit" => "' . $unit . '", "snap" => "' . $snap . '", "stamp" => "' . $stamp . '"' . $more . ']';
    $plan = $as('return rsPlan(' . $req('share:appdata', $good, ', "old" => "' . $old . '"') . ');');
    same('restore old: the plan - beside the original like any other, said where it comes from', [[], "tank/appdata.restored-$stamp", $old, "homeserver: share:appdata.old-$old@$good", true],
        [$plan['blockers'] ?? null, $plan['steps'][0]['dataset'] ?? null, $plan['steps'][0]['old'] ?? null, $plan['source']['path'] ?? null, in_array('note.partner_old', array_column($plan['notes'] ?? [], 'key'), true)]);
    same('restore old: that moment without the copy it lies in, a copy the partner didn\'t name - blocked; a stamp out of shape - refused',
        ['restore_partner_no_snap', 'restore_partner_no_snap', 'unknown_target'],
        [$as('return rsPlan(' . $req('share:appdata', $good, '') . ');')['blockers'][0]['key'] ?? null, $as('return rsPlan(' . $req('share:appdata', $good, ', "old" => "20261001-0100"') . ');')['blockers'][0]['key'] ?? null,
         $as('return rsPlan(' . $req('share:appdata', $good, ', "old" => "../x"') . ');')['problem'] ?? null]);
    $vm = $as('return rsPlan(' . $req('vm:Debian_VM', $good, ', "old" => "' . $old . '"') . ');');
    same('restore old: a VM out of an earlier copy - its package from the place\'s earlier copy of the very same run', [['vm:Debian_VM', $good, $old], ['place', $good, $old]],
        array_values(array_map(fn ($x) => [$x['unit'], $x['snap'], $x['old'] ?? null], array_filter($vm['steps'] ?? [], fn ($x) => $x['do'] === 'pull'))));
    partnerTestCalls($A['bin']);
    $run = $as('$p = rsPlan(' . $req('share:appdata', $good, ', "old" => "' . $old . '"') . '); $jid = rsLaunch($p, false); $code = rsJob([$jid]); return ["code" => $code, "j" => rsJournal($jid)];');
    $sent = array_values(array_filter(array_map(fn ($c) => $c[0] === 'ssh' ? (string) end($c) : '', partnerTestCalls($A['bin'])), fn ($w) => str_starts_with($w, 'send-back')));
    same('restore old: the pull - the door sends exactly that copy, it landed beside, a moment for his restores of the share', [0, 'ok', ["send-back share:appdata.old-$old $good"], 'share:appdata', '/mnt/user/appdata'],
        [$run['code'] ?? null, $run['j']['result'] ?? null, $sent, $run['j']['pulled'][0]['unit'] ?? null, $run['j']['pulled'][0]['path'] ?? null], json_encode($run['j']['steps'] ?? $run));
    // ---- to the end of the way: that copy becomes the share, though the partner has newer moments - and what the next backup then does is said
    $jid = (string) ($run['j']['id'] ?? '');
    $sreq = '["kind" => "partner_swap", "id" => "' . $jid . '", "stamp" => "' . gmdate('Ymd-His', time() - 1800) . '"]';
    $swap = $as('$GLOBALS["rs"]["shares_ini"] = ["appdata" => ["useCache" => "only", "cachePool" => "tank"]]; return rsPlanPartnerSwap(' . $sreq . ', "' . gmdate('Ymd-His', time() - 1800) . '");');
    same('restore old: swapped in as the share - not refused for the newer moments there; the next backup sends it whole: said, never «goes on from there»', [false, true, false, true],
        [in_array('restore_swap_not_newest', array_column($swap['blockers'] ?? ['x'], 'key'), true), in_array('note.swap_partner_whole', array_column($swap['notes'] ?? [], 'key'), true),
         in_array('note.swap_partner_goes_on', array_column($swap['notes'] ?? [], 'key'), true), in_array('swap_in', array_column($swap['steps'] ?? [], 'do'), true)], json_encode($swap));
    // a line that drops while they are listed: one question more, then none; the last list stays, «as of»
    $before = $as('return rspHeld("' . $id . '");');
    foreach (['/\\.old-/' => 'the earlier copies are listed', '/^list$/' => 'the first question of all'] as $re => $say) {
        file_put_contents("$A[bin]/silent", $re);
        partnerTestCalls($A['bin']);
        $as('rspLookJob([]); return true;');
        $calls = $asked();
        $h = $as('return rspHeld("' . $id . '");');
        same("restore old: the line drops while $say - asked no further, what was known stays, not reachable", [1, false, 'unreachable', $before['looked'], $before['units'], $before['old']],
            [count(preg_grep($re, $calls)) + ($re === '/^list$/' ? count($calls) - 1 : 0), $h['reachable'] ?? null, $h['why'] ?? null, $h['looked'] ?? null, $h['units'] ?? null, $h['old'] ?? null], json_encode($calls));
    }
    unlink("$A[bin]/silent");
    // only the earlier copy is left (the whole transfer after the loss never got through): there, named as what it is, and the way to it
    $as('$h = rspHeld("' . $id . '"); $h["units"] = ["place" => [], "share:appdata" => [], "vm:Debian_VM" => []]; partnerWritePrivate(rspHeldFile("' . $id . '"), ["v" => 1] + $h); return true;');
    $chips = $as('return [rspChips(rspState(), ["appdata"]), rspChips(rspState(), [], "Debian_VM")];');
    same('restore old: nothing but the earlier copy left - the rows of the share and the VM still name the partner', [[0, null, 1791100000], [0, null, 1791100002]],
        array_map(fn ($c) => [$c[0]['n'] ?? null, $c[0]['newest'] ?? null, $c[0]['old']['newest'] ?? null], $chips ?? []));
    $vm = $as('return rsPlan(' . $req('vm:Debian_VM', $good, ', "old" => "' . $old . '"') . ');');
    same('restore old: … a VM with the place there only as an earlier copy - its package comes along, never «no package there»', [['place', $good, $old], false],
        [array_values(array_map(fn ($x) => [$x['unit'], $x['snap'], $x['old'] ?? null], array_filter($vm['steps'] ?? [], fn ($x) => $x['do'] === 'pull')))[1] ?? null, in_array('note.partner_no_package', array_column($vm['notes'] ?? [], 'key'), true)]);
    // the place has no moment of these disks' run any more: the last one before them, and said - never silently the newest
    $as('$h = rspHeld("' . $id . '"); $s = fn ($n, $c) => ["name" => $n, "used" => 1, "referenced" => 1, "creation" => $c]; $h["old"] = array_values(array_filter($h["old"], fn ($o) => $o["unit"] !== "place"));'
        . '$h["units"]["place"] = [$s("uso-backup-20261001-0200", 1790800000), $s("uso-backup-20261003-0200", 1791000000), $s("uso-backup-20261007-0200", 1791336002)]; partnerWritePrivate(rspHeldFile("' . $id . '"), ["v" => 1] + $h); return true;');
    $vm = $as('return rsPlan(' . $req('vm:Debian_VM', $good, ', "old" => "' . $old . '"') . ');');
    same('restore old: … the place without a moment of that run - the last one before it, said', ['uso-backup-20261003-0200', ['when' => 1791000000, 'disks' => 1791100002]],
        [array_values(array_filter($vm['steps'] ?? [], fn ($x) => $x['do'] === 'pull' && $x['unit'] === 'place'))[0]['snap'] ?? null, array_column($vm['notes'] ?? [], 'params', 'key')['note.partner_place_other'] ?? null]);
    $zb = json_decode((string) file_get_contents("$B[bin]/zfs.json"), true);
    check('restore old: nothing of it changed at the partner', isset($zb['snaps']["$pd/share-appdata.old-$old@$good"], $zb['ds']["$pd/share-appdata"]));
    hardeningRm($tmp);
}

/** The pages under node: Mr. Backupsy's setup and tile, Mr. Restori's list of moments */
function testPartnerCopyPages(): void
{
    $node = testsNode();
    if ($node === '') {
        check('partner copy pages: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('partner-pages');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, t) => ({ tag, className: cls || '', textContent: t == null ? '' : String(t), children: [], dataset: {}, style: {}, title: '', disabled: false,
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c.filter((x) => x !== '')); }, setAttribute() {}, addEventListener() {} });
globalThis.Office = { scope: () => T, t: T, el, fmt: { size: (b) => `${b} B`, relative: (t) => `R${t}`, date: (t) => `D${t}`, bitrate: (x) => `${x} Mbit/s` }, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {},
  has: () => true, strings: {}, store: () => null, storeJson: () => null, agent: { running: true }, config: { host: 'me' }, desks: new Map(), place: (k, n) => n, keepInPlace: () => {},
  sections: () => ({ places: () => [] }), dialog: () => {}, namesSome: (l) => l.join(', ') };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;
const ID = '2ec7accd';
const plan = JSON.parse(fs.readFileSync(process.argv[3], 'utf8')).plan;
const kids = (list) => { const p = JSON.parse(JSON.stringify(plan)); const a = p.shares.find((x) => x.name === 'appdata'); a.children = list; delete a.partner_left; return p; };
const out = {};
// the very first taking-on: the plan was made while the share went to no partner - its partner_left says nothing then
S.plan = kids(['cache/appdata/drop', 'cache/appdata/drop/inner', 'cache/appdata/x.aside-20261201-101010', 'cache/appdata/.UnraidSecretaryOffice-trash-1-y', 'cache/appdata/grafana']);
['O', 'P'].forEach((k) => { S.plan[k]['app|Grafana|partner'] = [ID]; S.plan[k]['app|Grafana|folder'] = ['appdata/grafana']; });
b.setupDraftFromPlan();
out.first = b.unitLeft('share:appdata', [ID], S.plan);
out.apply = b.partnerApplyLines().map((l) => l[1]).join(' ');
out.owned = (b.dset('app|Grafana|partner', []), b.unitLeft('share:appdata', [ID], S.plan).map((c) => c.folder));
b.dset('share|appdata|exclude_dataset', ['cache/appdata/drop']);
out.excluded = b.unitLeft('share:appdata', [ID], S.plan).map((c) => c.folder);
S.plan = kids(['cache/appdata/grafana', 'cache/appdata/grafana/db']);
['O', 'P'].forEach((k) => { S.plan[k]['app|Grafana|partner'] = [ID]; S.plan[k]['app|Grafana|folder'] = ['appdata/grafana']; });
b.setupDraftFromPlan();
out.app = [b.unitLeft('app:Grafana', [ID], S.plan).map((c) => c.folder), b.unitLeft('share:appdata', [ID], S.plan)];
// the run, the row, the tile
const last = (more) => ({ run: 'r', time: 5, sent: 1, bytes: 1, mbit: 1, units: [], skipped: [], failed: [], left: [], ...more });
const p = (l, space) => ({ id: ID, name: 'Tower', units: ['share:a'], last: l, space });
const full = { used: 39, quota: 40, aside: 3, time: 7 };
out.left = [b.leftLines({ partner: [{ name: 'Tower', left: [{ path: 'Archiv/Fotos' }, { path: 'Archiv/Fotos' }] }, { name: 'B', left: [] }, { name: 'old engine' }] }), b.partnerShort(p(last({ left: [{ path: 'Archiv/Fotos' }] })))];
out.full = b.partnerShort(p(last({ sent: 0, failed: [{ unit: 'share:a', why: 'refused_quota' }] }), full));
out.space = [b.partnerSpace(p(null, full)), b.partnerSpace(p(null, { used: 39, quota: null, aside: null, time: 7 })), b.partnerSpace(p(null, null)), b.partnerSpace({ name: 'old agent' })];
Office.strings = { 'backup.warn_code.partner_quota': '{partner}' };
out.quota = b.warnLines({ finished: 9, warning_items: [{ code: 'partner_quota', params: { partner: 'Tower', used: '39', quota: '40' } }, { code: 'partner_quota', params: { partner: 'Tower' } }] });
out.less = [{ level: 'local', partners: ['Tower'], why: [], missed: [], lacks: [{ name: 'Tower', list: ['Fotos'] }] }, { level: 'local', why: ['x'] }, { level: 'local', missed: [{}] }, { off: true, why: ['x'] }].map((x) => b.lessThanSet && b.lessThanSet(x));
b.setState && b.setState({ history: [{ run: 'r', finished: 9, warning_items: [{ code: 'partner_quota', params: { partner: 'Tower', used: '5', quota: '5' } }] }] });
out.then = [b.partnerShort(p(last({ sent: 0, failed: [{ unit: 'share:a', why: 'refused_quota' }] }), full)), b.partnerSpace(p(last({}), full)), b.partnerSpace(p(last({}), { ...full, time: 12 }))];
b.setState && b.setState(null);
out.skipped = b.partnerParts ? b.partnerParts(p(last({ skipped: [{ unit: 'app:Jellyfin', why: 'no_dataset' }, { unit: 'vm:Win', why: 'no_dataset' }] }))).join('|') : '';
out.pool = b.partnerShort(p(last({ sent: 0, failed: [{ unit: 'share:a', why: 'no_space' }] }), { ...full, free: 2 }));
out.sum = b.protSum([{ level: 'local', partners: ['Tower'], lacks: [{ name: 'Tower', list: ['Fotos'] }] }, { level: 'local', partners: ['Tower'] }]);
(0, eval)(fs.readFileSync(process.argv[4], 'utf8'));
const r = OFFICE_DESK_TESTS.restore;
const texts = (n) => (typeof n === 'string' ? [n] : [n.textContent, ...n.children.flatMap(texts)]).filter(Boolean);
const snap = (name, creation) => ({ name, creation, referenced: 5, used: 0 });
const box = r.partnerMoments({ id: ID, name: 'Tower' }, { unit: 'share:Archiv', snaps: [snap('uso-backup-2', 2)], old: [{ stamp: '20261223-0331', time: 9, bytes: 700, snaps: [snap('uso-backup-1', 1)] }] });
out.moments = texts(box).map((t) => t.trim()).filter((t) => /^(D\d|uso-|pt\.(newest|old_newest|old_head|old_size|unit_empty)|pt\.bring)/.test(t));
out.each = texts(r.partnerMoments({ id: ID, name: 'Tower' }, { unit: 'share:Archiv', snaps: [{ ...snap('uso-backup-2', 2), lacks: ['Fotos'] }, snap('uso-backup-1', 1)], old: [{ stamp: '20261223-0331', time: 9, bytes: 7, snaps: [{ ...snap('uso-backup-0', 0), lacks_maybe: ['Fotos'] }] }] })).filter((t) => /^(uso-|pt\.lacks)/.test(t));
out.none = texts(r.partnerMoments({ id: ID, name: 'Tower' }, { unit: 'share:Archiv', snaps: [], old: [{ stamp: '20261223-0331', time: null, bytes: null, snaps: [snap('uso-backup-1', 1)] }] })).filter((t) => /^(pt\.(unit_empty|only_old|old_head)|uso-)/.test(t));
console.log(JSON.stringify(out));
JS);
    $raw = (string) shell_exec(implode(' ', array_map('escapeshellarg', [$node, "$tmp/t.js", OFFICE_WEB . '/desks/backup/desk.js', OFFICE_DIR . '/tests/ui/states/post/backup.setup_get.json', OFFICE_WEB . '/desks/restore/desk.js'])) . ' 2>&1');
    $r = json_decode($raw, true) ?: ['raw' => substr($raw, 0, 2000)];
    same('setup left: a share put onto a partner - at once what stays here, by the draft: the topmost dataset; not what goes as an app of its own, was put aside or lies in the storeroom',
        [['dataset' => 'cache/appdata/drop', 'folder' => 'drop']], $r['first'] ?? $r);
    check('setup left: … said in the Apply dialog\'s list too', str_contains($r['apply'] ?? '', 'appdata (setup.partner_left {"list":"drop"})'), $r['apply'] ?? '');
    same('setup left: the app taken off the partner - its dataset stays here too; one left out of the backup is not named', [['drop', 'grafana'], ['grafana']], [$r['owned'] ?? null, $r['excluded'] ?? null]);
    same('setup left: a dataset inside an app\'s own one - named at the app, not at the share', [['grafana/db'], []], $r['app'] ?? null);
    same('partner left: a run\'s line per partner, each folder once; on the tile', [['partner.left_line {"name":"Tower","list":"Archiv/Fotos"}'], 'partner.short_sent {"name":"Tower","when":"R5"} · partner.tile_left {"list":"Archiv/Fotos"}'], $r['left'] ?? null);
    same('partner full: the tile names the reason with the partner\'s numbers and when', 'partner.tile_none {"name":"Tower","when":"R5"} · partner.short_failed {"n":1} · partner.why_short.refused_quota (39 B / 40 B, D7)', $r['full'] ?? null);
    same('partner space: of its quota with its earlier copies; no limit; never answered, an older agent - nothing',
        ['partner.space {"name":"Tower","used":"39 B","quota":"40 B","when":"D7"} partner.space_aside {"size":"3 B"}', 'partner.space_open {"name":"Tower","used":"39 B","when":"D7"}', '', ''], $r['space'] ?? null);
    same('partner full: the run\'s warning with the numbers of that run; an older engine\'s without', 2, count($r['quota'] ?? []));
    check('partner full: … as it says', str_contains($r['quota'][0] ?? '', 'partner.quota_then {"used":"39 B","quota":"40 B","when":"D9"}') && !str_contains($r['quota'][1] ?? 'partner.quota_then', 'partner.quota_then'), json_encode($r['quota'] ?? null));
    same('protection in all: a gap no partner ever takes is not «less than set» - a reason, a partner that missed it are; off is off', [false, true, true, false], $r['less'] ?? null);
    same('partner full: the last run found it full after the partner\'s last answer - that run\'s numbers, on the tile and in the row; a newer answer goes before',
        ['partner.tile_none {"name":"Tower","when":"R5"} · partner.short_failed {"n":1} · partner.why_short.refused_quota (5 B / 5 B, D9)', 'partner.space {"name":"Tower","used":"5 B","quota":"5 B","when":"D9"}',
         'partner.space {"name":"Tower","used":"39 B","quota":"40 B","when":"D12"} partner.space_aside {"size":"3 B"}'], $r['then'] ?? null);
    check('partner skipped: which ones, not only how many', str_contains($r['skipped'] ?? '', 'Jellyfin') && str_contains($r['skipped'] ?? '', 'Win') && str_contains($r['skipped'] ?? '', '"n":2'), $r['skipped'] ?? '');
    same('restore: every state of a copy says what it lacks - by its run\'s record, or perhaps; an earlier copy\'s too', ['uso-backup-2', 'pt.lacks {"list":"Fotos"}', 'uso-backup-1', 'uso-backup-0', 'pt.lacks_maybe {"list":"Fotos"}'], $r['each'] ?? null);
    same('partner full: its pool is - what is free there, not the quota\'s numbers', 'partner.tile_none {"name":"Tower","when":"R5"} · partner.short_failed {"n":1} · partner.why_short.no_space (partner.short_free {"size":"2 B"}, D7)', $r['pool'] ?? null);
    check('protection in all: a copy that isn\'t whole is said beside the count', str_contains($r['sum'] ?? '', 'protection_sum_lacks {"n":1}'), $r['sum'] ?? '');
    same('restore old: the unit\'s moments, then the earlier copy with when and how big, its own moments, each with its button',
        ['D2', 'pt.newest', 'uso-backup-2', 'pt.bring', 'pt.old_head {"when":"D9"}', 'pt.old_size {"size":"700 B"}', 'D1', 'pt.old_newest', 'uso-backup-1', 'pt.bring'],
        array_map('trim', $r['moments'] ?? []));
    same('restore old: nothing whole there yet, only the earlier copy - both said, never «nothing there»; no time known: the stamp', ['pt.only_old {"when":"D1"}', 'pt.old_head {"when":"20261223-0331"}', 'uso-backup-1'], $r['none'] ?? null);
    hardeningRm($tmp);
}

/** RT12, the door: which names of an earlier copy it takes at all, and that a ticket reaches none of a unit it isn't for */
function testPartnerOldDoor(): void
{
    if (posix_geteuid() !== 0) {
        check('door old names: root only — not run here', true);
        return;
    }
    $tmp = hardeningTmp('partner-old-door');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [, $B, $id] = restorePartnerTestPair($tmp);
    $other = 'b2c3d4e5';
    $parent = 'vault/' . PARTNER_PARENT;
    $old = '20261005-0331';
    $snap = 'uso-backup-20261004-0200';
    $long = str_repeat('n', 64);
    $zb = json_decode((string) file_get_contents("$B[bin]/zfs.json"), true);
    foreach (["$parent/$id/share-appdata.old-$old", "$parent/$id/vm-Debian_VM.old-$old", "$parent/$id/share-$long.old-$old", "$parent/$other", "$parent/$other/share-appdata.old-$old", "$parent/$other/share-theirs.old-$old"] as $ds) {
        $zb['ds'][$ds] = ['used' => 700];
        $zb['snaps']["$ds@$snap"] = ['userrefs' => 0, 'used' => 10, 'written' => 10, 'creation' => str_contains($ds, $other) ? 2 : 1];
    }
    file_put_contents("$B[bin]/zfs.json", json_encode($zb));
    $why = function (array $r): string { $l = array_merge($r['out'], $r['err'])[0] ?? []; return ($l['ok'] ?? null) === true ? 'taken' : (string) ($l['why'] ?? $r['raw']); };
    $pair = fn (string $cmd): string => $why(partnerTestDoor($B, $cmd, '', $id));

    // ---- the shape: nothing but a unit, .old-, a stamp - and never a byte of zfs for what isn't
    same('door old names: the longest unit name there is, its earlier copy listed and sent back', ['taken', 'taken'], [$pair("list share:$long.old-$old"), $pair("send-back share:$long.old-$old $snap")]);
    partnerTestCalls($B['bin']);
    foreach (["share:appdata.old-$old/.." => 'malformed', "share:appdata.old-$old/../vm-Debian_VM" => 'malformed', "share:../$other/share-appdata.old-$old" => 'malformed', "share:appdata.old-$old\n" => 'malformed',
              "share:appdata.old-$old " => 'malformed', "share:appdata.old-$old@$snap" => 'malformed', "share:n$long.old-$old" => 'bad_unit', 'share:' . str_repeat('n', 300) . ".old-$old" => 'malformed',
              "place.old-$old-0" => 'bad_unit', "place.old-$old-1000" => 'bad_unit', "place.old-$old.old-$old" => 'bad_unit', "place.old-$old.." => 'bad_unit', "place.old-" => 'bad_unit', ".old-$old" => 'bad_unit', "share:.old-$old" => 'bad_unit', "share:..old-$old" => 'bad_unit'] as $u => $want) {
        same('door old names: refused - ' . json_encode(substr($u, 0, 60)), [$want, $want], [$pair("list $u"), $pair("send-back $u $snap")]);
    }
    same('door old names: … and zfs was never asked for any of them', [], array_values(array_filter(partnerTestCalls($B['bin']), fn ($c) => in_array($c[0], ['zfs', 'zpool'], true))));
    same('door old names: the newline refused at the end of the whole request too', 'malformed', $pair("send-back share:appdata.old-$old $snap\n"));

    // ---- a ticket for one unit: that one's earlier copies, never another's, never another pair's
    $t = 'f1e2d3c4';
    $ticket = var_export([['id' => $t, 'of' => $id, 'name' => 'newbox', 'address' => '192.168.77.9', 'from' => '192.168.77.9', 'key' => partnerFingerprint(partnerTestKey()),
        'created' => time() + 3600 - PARTNER_TICKET_DAYS * 86400, 'expires' => time() + 3600, 'units' => ['share:appdata']]], true);
    $rec = fn (array $units): mixed => partnerTestAs($B, 'partnerWritePrivate(partnerDir() . "/received/' . $id . '.json", ["pair" => "' . $id . '", "units" => ' . var_export(array_fill_keys($units, ['snap' => $snap, 'time' => 1, 'snaps' => 1]), true) . ']); return true;');
    partnerTestAs($B, 'partnerTicketsWrite(' . $ticket . '); return true;');
    $rec(['share:appdata']);
    $tick = fn (string $cmd): array => partnerTestDoor($B, $cmd, '', "ticket-$t");
    same('door old names: a ticket - the earlier copy of its unit read and sent back', ['taken', 'taken'], [$why($tick("list share:appdata.old-$old")), $why($tick("send-back share:appdata.old-$old $snap"))]);
    same('door old names: … its bare `list` names that one alone', [['share:appdata', $old]], array_map(fn ($a) => [$a['unit'], $a['stamp']], $tick('list')['out'][0]['aside'] ?? []));
    same('door old names: … another unit\'s, the backup place\'s, a name built on its own unit\'s copy, another pair\'s: never',
        ['unit_not_agreed', 'unit_not_agreed', 'unit_not_agreed', 'unit_not_agreed', 'unit_not_agreed', 'malformed'],
        [$why($tick("list vm:Debian_VM.old-$old")), $why($tick("send-back vm:Debian_VM.old-$old $snap")), $why($tick("list place.old-$old")), $why($tick("list share:appdata.old-$old.old-$old")),
         $why($tick("send-back share:theirs.old-$old $snap")), $why($tick("list share:../$other/share-appdata.old-$old"))]);
    same('door old names: … and what it reads under a name two pairs have is its own pair\'s', [1], array_column($tick("list share:appdata.old-$old")['out'][0]['snaps'] ?? [], 'creation'));
    same('door old names: … nothing written with it', 'ticket_verb', $why($tick("recv share:appdata.old-$old uso-backup-20261009-0200")));
    hardeningRm($tmp);
}

/** The gone server of the two tests below: its settings, its last run's list of datasets, its apps and VMs as his state has them */
function partnerHoldsServer(string $tmp): array
{
    @mkdir("$tmp/server/shares", 0700, true);
    file_put_contents("$tmp/server/settings.ini", "[share \"media\"]\nmode = off\n[app \"Jellyfin\"]\nfolder = appdata/jellyfin\n[app \"Two\"]\nfolder = appdata/two\nfolder = photos/two\n[app \"Deep\"]\nfolder = appdata/deep/data\n");
    $ds = ['appdata', 'appdata/jellyfin', 'appdata/jellyfin/cache', 'appdata/jellyfin/cache/x', 'appdata/jellyfin/old.aside-20261201-100000', 'appdata/two', 'photos/two', 'photos/two/raw', 'appdata/lone', 'appdata/a', 'appdata/b',
        'domains/One', 'domains/sub/Below', 'domains/Far', 'vms2/Far', 'domains/Half', 'docs/Fotos'];
    file_put_contents("$tmp/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\n" . implode('', array_map(fn ($d) => "cache/$d 1G 1G /mnt/cache/$d\n", $ds)));
    file_put_contents("$tmp/server/run.json", json_encode(['run' => '20261223-0440', 'files' => [['path' => 'zfs-list.txt', 'run' => '20261223-0440']]]));
    $f = fn (string $p): array => ['share' => explode('/', $p)[0], 'path' => "/mnt/user/$p", 'places' => [], 'whole' => !str_contains($p, '/')];
    $app = fn (string $n, array $dirs, array $shares = []): array => ['id' => $n, 'name' => $n, 'folders' => array_map($f, $dirs), 'shares' => array_map($f, $shares)];
    $vm = fn (string $n, array $dirs, array $disks): array => ['id' => $n, 'name' => $n, 'folders' => array_map($f, $dirs), 'disks' => array_map(fn ($d) => ['target' => 'vda', 'source' => $d], $disks)];
    return ['partners' => [], 'shares_back' => [], 'server' => ['set' => ['shares' => [['name' => 'docs', 'mode' => 'snapshot', 'partner' => true], ['name' => 'media', 'mode' => 'off', 'partner' => false]]]],
        'apps' => [$app('Jellyfin', ['appdata/jellyfin'], ['media']), $app('Two', ['appdata/two', 'photos/two']), $app('Deep', ['appdata/deep']), $app('Lone', ['appdata/lone', 'media/lone']), $app('Which', ['appdata/a', 'appdata/b']), $app('Plain', ['appdata/plain', 'media/x'])],
        'vms' => [$vm('One', ['domains/One'], ['/mnt/user/domains/One/a.img', '/mnt/cache/domains/One/b.img']), $vm('Below', ['domains/sub'], ['/mnt/user/domains/sub/Below/a.img']),
            $vm('Far', ['domains/Far', 'vms2/Far'], ['/mnt/user/domains/Far/a.img', '/mnt/user/vms2/Far/b.img']), $vm('Half', ['domains/Half', 'vms2/Half'], ['/mnt/user/domains/Half/a.img', '/mnt/user/vms2/Half/b.img'])]];
}

/** The copy of an app's or a VM's own unit at a partner is one dataset: which folders it holds, or that nobody knows */
function testPartnerUnitHolds(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('partner-holds');
    $state = partnerHoldsServer($tmp);
    $set = backupReadSettings("$tmp/server/settings.ini");
    $mark = function (?array $sent = null, string $dir = 'server', ?array $s = null) use ($tmp, $state, $set): array {
        $ctx = ['old_shares' => "$tmp/$dir/shares", 'old_bases' => true, 'fs' => ['cache' => 'zfs'], 'settings' => []];
        return rspUnitMark($state, $s ?? $set, $ctx, $sent);
    };
    $m = $mark();
    $holds = fn (array $m, string $k): array => array_map(fn ($h) => $h === null ? null : array_map(fn ($p) => substr($p, 10), $h), array_column($m[$k], 'unit_holds', 'name'));
    same('partner unit: an app\'s - its first [app] folder down to <share>/<folder>, never a second one nor a share it only has mounted; no such line: the one dataset only it has a folder in; two of them, or none: not known',
        ['Jellyfin' => ['appdata/jellyfin'], 'Two' => ['appdata/two'], 'Deep' => ['appdata/deep'], 'Lone' => ['appdata/lone'], 'Which' => null, 'Plain' => null], $holds($m, 'apps'));
    same('partner unit: a VM\'s - the one dataset its disks lie in, a deeper one too; disks in two datasets: not known; a second disk in an ordinary folder isn\'t in it',
        ['One' => ['domains/One'], 'Below' => ['domains/sub'], 'Far' => null, 'Half' => ['domains/Half']], $holds($m, 'vms'));
    same('partner unit: … and that dataset itself: a VM\'s can lie deeper than its folder', ['/mnt/user/appdata/jellyfin', '/mnt/user/domains/sub/Below', null], [$m['apps'][0]['unit_ds'], $m['vms'][1]['unit_ds'], $m['vms'][2]['unit_ds']]);
    $x = $mark(['p1' => ['app:Which' => ['dataset' => 'cache/appdata/b'], 'app:Two' => ['dataset' => 'cache/photos/two'], 'vm:Far' => ['dataset' => 'cache/vms2/Far']]]);
    same('partner unit: on the server itself what the engine sent goes before', [['appdata/b'], ['photos/two'], ['vms2/Far'], ['appdata/jellyfin']], [$holds($x, 'apps')['Which'], $holds($x, 'apps')['Two'], $holds($x, 'vms')['Far'], $holds($x, 'apps')['Jellyfin']]);
    $x = $mark(null, 'none', []);
    same('partner unit: no settings and no list - only what has a single folder and nothing else is known', [null, null, ['appdata/deep'], null, ['domains/One'], null],
        [$holds($x, 'apps')['Jellyfin'], $holds($x, 'apps')['Two'], $holds($x, 'apps')['Deep'], $holds($x, 'apps')['Lone'], $holds($x, 'vms')['One'], $holds($x, 'vms')['Half']]);
    same('partner unit: a folder that was a dataset of its own, and the topmost inside it - nothing he put aside; the old server\'s shares too',
        [[true, ['appdata/jellyfin/cache']], [false, null], ['docs/Fotos'], null],
        [[$m['apps'][0]['folders'][0]['own_ds'] ?? false, $m['apps'][0]['folders'][0]['ds_in'] ?? null], [$m['apps'][5]['folders'][0]['own_ds'] ?? false, $m['apps'][5]['folders'][0]['ds_in'] ?? null], $m['server']['set']['shares'][0]['ds_in'] ?? null, $m['server']['set']['shares'][1]['ds_in'] ?? null]);
    $ctx = ['old_shares' => "$tmp/server/shares"];
    same('partner unit: the dialog before it is fetched - what is missing in the one dataset it is, not in the app\'s second folder', [['cache'], []],
        [rspUnitGaps($ctx, 'app:Jellyfin', 'uso-backup-20261223-0440', $m)['names'], rspUnitGaps($ctx, 'app:Two', 'uso-backup-20261223-0440', $m)['names']]);
    $m['partners'] = [['id' => 't1', 'name' => 'Vault', 'units' => [['unit' => 'share:appdata', 'snaps' => [['name' => 's']], 'newest' => 5]]]];
    $m = rspChipsAnew($m);
    same('partner unit: the chip «at <partner>» on a new server - the share\'s copy is without a folder that was a dataset of its own', [[], ['share:appdata']],
        [array_column($m['apps'][0]['at_partner'], 'unit'), array_column($m['apps'][5]['at_partner'], 'unit')]);
    $GLOBALS['rs'] = $saved;
    hardeningRm($tmp);
}

/** «Onto a new server», steps 2, 3 and 7: only what the copies really hold is said to lie there (the finding on uso-test4: «media: Jellyfin») */
function testPartnerUnitPage(): void
{
    $tmp = hardeningTmp('partner-holds-page');
    $f = fn (string $p, array $more = []): array => $more + ['share' => explode('/', $p)[0], 'path' => "/mnt/user/$p", 'whole' => !str_contains($p, '/'), 'places' => [], 'containers' => [], 'offsite' => [], 'taken' => false, 'protection' => null, 'protection_note' => null, 'snaps' => 0, 'exists' => false, 'asleep' => false];
    $own = ['own_ds' => true];
    $app = fn (string $n, array $folders, array $shares, ?array $holds): array => ['id' => $n, 'name' => $n, 'path' => "/b/apps/$n", 'folders' => $folders, 'shares' => $shares, 'unit_holds' => $holds, 'at_partner' => [], 'templates' => [], 'compose' => null,
        'dumps' => [], 'sqlite' => [], 'nextcloud' => [], 'own_backups' => [], 'containers' => [], 'present' => false, 'needs' => [], 'stale' => false, 'immich' => false, 'db_only' => false, 'kopia' => [], 'time' => 5, 'result' => 'ok', 'type' => 'template'];
    $vm = fn (string $n, array $folders, ?array $holds): array => ['id' => $n, 'name' => $n, 'path' => "/b/vms/$n", 'folders' => $folders, 'unit_holds' => $holds, 'at_partner' => [], 'disks' => [], 'disks_else' => false, 'kopia' => [], 'needs' => [], 'state' => 'missing', 'time' => 5,
        'xml' => "$n.xml", 'uuid' => 'u', 'nvram' => [], 'tpm' => false, 'snapshotdb' => false, 'autostart' => false, 'hostdev' => 0, 'stale' => false];
    $u = '/mnt/user/';
    $apps = [
        $app('Jellyfin', [$f('appdata/jellyfin', $own + ['ds_in' => ['appdata/jellyfin/cache']])], [$f('media')], ["{$u}appdata/jellyfin"]),       // its own dataset, a big share only mounted
        $app('Two', [$f('stuff/two', $own), $f('photos/two', $own)], [], ["{$u}stuff/two"]),                                                        // a second folder in another share
        $app('Which', [$f('odd/a', $own), $f('odd/b', $own)], [], null),                                                                             // nobody knows which one went
        $app('Bare', [$f('appdata/bare', $own)], [$f('media')], null),                                                                               // no unit of its own there; its folder isn't in appdata's copy either
        $app('Fine', [$f('appdata/fine')], [], null)];
    $vms = [$vm('Half', [$f('domains/Half', $own), $f('vms2/Half')], ["{$u}domains/Half"]), $vm('One', [$f('domains/One', $own)], ["{$u}domains/One"])];
    $shares = [];
    foreach (['appdata' => true, 'docs' => true, 'domains' => false, 'media' => false, 'odd' => false, 'photos' => false, 'stuff' => false, 'vms2' => false] as $n => $p) {
        $shares[] = ['name' => $n, 'mode' => $n === 'media' ? 'off' : 'snapshot', 'partner' => $p] + ($n === 'docs' ? ['ds_in' => ['docs/Fotos']] : ($n === 'appdata' ? ['ds_in' => ['appdata/bare', 'appdata/jellyfin']] : []));
    }
    $unit = fn (string $n): array => ['unit' => $n, 'known' => true, 'why' => null, 'newest' => 5, 'snaps' => [['name' => 'uso-backup-20261223-0440', 'creation' => 5, 'referenced' => 9]]];
    $ticket = ['id' => 't1', 'name' => 'Vault', 'kind' => 'ticket', 'of' => 'OldBox', 'expires' => 99, 'looked' => 5, 'tried' => 5, 'reachable' => true, 'why' => null, 'looking' => false, 'pools' => [],
        'units' => array_map($unit, ['place', 'share:appdata', 'share:docs', 'app:Jellyfin', 'app:Two', 'app:Which', 'vm:Half', 'vm:One'])];
    $state = fn (array $set = [], array $more = []): array => newServerState($more + ['apps' => $apps, 'vms' => $vms, 'partners' => [$ticket], 'run_time' => 5, 'offsite' => array_replace(newServerState()['offsite'], ['from' => 'packages']),
        'server' => ['set' => $set + ['host' => 'OldBox', 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [], 'targets' => [], 'shares' => $shares]]]);
    // the same with «main» on: a folder with a Kopia source of its own holds what the partner's copy is without
    $off = $state(['kopia' => true]);
    $off['apps'][3]['folders'][0]['taken'] = true;
    $off['apps'][1]['folders'][1]['taken'] = true;
    $off['vms'][0]['folders'][1]['taken'] = true;
    // … and a USB target instead
    $usb = $off;
    $usb['server']['set']['kopia'] = false;
    $usb['server']['set']['targets'] = [['id' => UF_ID, 'name' => 'USO-7e57', 'level' => 'usb', 'mode' => 'files']];
    // no ticket: by the settings alone (vm_partner); an answered unit without a moment is no copy; an agent that doesn't say what a unit holds
    $noTicket = $state(['vm_partner' => ['Half']], ['partners' => []]);
    $empty = $state([], ['partners' => [['units' => [$unit('place'), $unit('share:appdata'), $unit('share:docs'), ['snaps' => [], 'newest' => null] + $unit('share:media'), ['snaps' => [], 'newest' => null] + $unit('vm:One')]] + $ticket]]);
    $older = $state();
    foreach (['apps', 'vms'] as $k) {
        $older[$k] = array_map(fn ($x) => array_diff_key($x, ['unit_holds' => 1]), $older[$k]);
    }
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => ['ticket' => $state(), 'offsite' => $off, 'usb' => $usb, 'settings' => $noTicket, 'empty' => $empty, 'older' => $older]], $lang);
        if ($r === null) {
            return;
        }
        same("partner copy page ($lang): every word is there", [], $r['missing']);
        if ($lang !== 'en') {
            continue;
        }
        $facts = function (string $c) use ($r): array {
            $x = $r['states'][$c]['facts'];
            return [$x['lostShares'], array_column($x['partShares'], 'units', 'name'), array_column($x['unsure'] ?? [], 'units', 'name'), $x['inside'] ?? null, $x['lostVms']];
        };
        same('partner copy page: step 7 - a share an app only has mounted, its second folder and a VM\'s second disk have no copy outside; what nobody knows is neither lost nor kept; a dataset in a share there is named',
            [['media', 'photos', 'vms2'], ['domains' => ['Half', 'One'], 'stuff' => ['Two']], ['odd' => ['Which']], ['appdata/bare', 'appdata/jellyfin/cache', 'docs/Fotos'], ['Half']], $facts('ticket'));
        same('partner copy page: step 2 - created first are the shares something comes back into, not «media»', ['UnraidSecretaryOffice', 'appdata', 'domains', 'stuff'], $r['states']['ticket']['facts']['first']);
        $block = function (string $c, string $from, string $to) use ($r): array {
            $m = $r['states'][$c]['move'];
            $a = array_search($from, $m, true);
            $b = array_search($to, $m, true);
            return $a === false ? ["«$from» isn't there"] : array_values(array_filter(array_slice($m, $a, ($b === false ? count($m) : $b) - $a), fn ($l) => $l !== ''));
        };
        same('partner copy page: step 3, word for word', ['These 3 shares are not at Vault. After everything from there is back, they are still empty here:', '- media: no copy outside OldBox', '- photos: no copy outside OldBox', '- vms2: no copy outside OldBox',
            'Of these shares only the following apps and VMs are at Vault, nothing else in them is:', '- domains: Half, One', '- stuff: Two', 'Of these shares I don\'t know what is in the partner\'s copy of these apps and VMs:', '- odd: Which',
            'These folders were ZFS datasets of their own and aren\'t at Vault:', '- appdata/bare', '- appdata/jellyfin/cache', '- docs/Fotos', 'Even with everything back from Vault, these apps and VMs miss data:', '- Jellyfin: appdata/jellyfin/cache, media', '- Two: photos', '- Bare: appdata/bare, media', '- Half: vms2'],
            $block('ticket', 'These 3 shares are not at Vault. After everything from there is back, they are still empty here:', 'As the old server had it set at its last backup; what really arrived there isn\'t known here. There may still be older copies on a USB disk or offsite.'));
        $s7 = implode("\n", array_slice($r['states']['ticket']['move'], (int) array_search('7. What does not come back', $r['states']['ticket']['move'], true)));
        check('partner copy page: … step 7 never says that media has a copy outside through Jellyfin', !str_contains($s7, 'media: Jellyfin') && str_contains($s7, '- media') && str_contains($s7, '- odd: Which') && str_contains($s7, '- docs/Fotos'), $s7);
        same('partner copy page: Kopia is asked folder by folder - what has a source of its own there is kept, media is not', [['media'], ['domains' => ['Half', 'One'], 'photos' => ['Two'], 'stuff' => ['Two'], 'vms2' => ['Half']], ['odd' => ['Which']], ['appdata/jellyfin/cache', 'docs/Fotos'], []], $facts('offsite'));
        $x = $r['states']['usb']['facts'];
        same('partner copy page: … a USB disk too, and what is only there is said apart', [['media'], ['appdata/jellyfin/cache', 'docs/Fotos'], [], ['Two', 'Bare'], ['Half']], [$x['lostShares'], $x['inside'], $x['lostVms'], $x['usbApps'], $x['usbVms']]);
        same('partner copy page: no ticket, by the settings alone - the VM\'s one dataset, not its second disk', [['media', 'odd', 'photos', 'stuff', 'vms2'], ['domains' => ['Half']], [], ['appdata/bare', 'appdata/jellyfin', 'docs/Fotos'], ['Half', 'One']], $facts('settings'));
        same('partner copy page: a unit the partner answered to have nothing of is no copy', [true, true], [in_array('media', $r['states']['empty']['facts']['lostShares'], true), in_array('One', $r['states']['empty']['facts']['lostVms'], true)]);
        same('partner copy page: a state of an older agent - known only where there is a single folder, the rest not known, never claimed', [[], ['domains' => ['One']], true, false],
            [$facts('older')[0] === [] ? [] : array_values(array_intersect($facts('older')[0], ['stuff', 'odd', 'domains'])), array_diff_key($facts('older')[1], []) ?: ['domains' => array_values(array_intersect($facts('older')[2]['domains'] ?? [], ['One']))],
             isset($facts('older')[2]['media'], $facts('older')[2]['photos'], $facts('older')[2]['vms2']), isset($facts('older')[1]['media'])]);
    }
    hardeningRm($tmp);
}

/** F6: an app that travels as its own unit has a way to its place on a new server, as a VM has; its share's copy doesn't offer the empty place */
function testPartnerAppPlace(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $savedBin = getenv('OFFICE_PARTNER_BIN');
    $tmp = hardeningTmp('partner-app-place');
    @mkdir("$tmp/bin", 0755, true);
    file_put_contents("$tmp/bin/zfs", "#!/bin/bash\necho 'dataset does not exist' >&2; exit 1\n");
    file_put_contents("$tmp/bin/zpool", "#!/bin/bash\n[ \"\$1\" = list ] && echo zz-pool\nexit 0\n");
    chmod("$tmp/bin/zfs", 0755);
    chmod("$tmp/bin/zpool", 0755);
    putenv("OFFICE_PARTNER_BIN=$tmp/bin");
    $f = fn (string $p, array $more = []): array => $more + ['share' => explode('/', $p)[0], 'path' => "/mnt/user/$p", 'whole' => !str_contains($p, '/')];
    $state = ['ds_run' => '20261223-0440', 'apps' => [
            ['id' => 'Jellyfin', 'name' => 'Jellyfin', 'folders' => [$f('appdata/jellyfin', ['own_ds' => true])], 'shares' => [$f('media')], 'unit_ds' => '/mnt/user/appdata/jellyfin'],
            ['id' => 'Which', 'name' => 'Which', 'folders' => [$f('appdata/a'), $f('appdata/b')], 'shares' => [], 'unit_ds' => null]],
        'vms' => [['id' => 'Below', 'name' => 'Below', 'folders' => [$f('domains/sub')], 'unit_ds' => '/mnt/user/domains/sub/Below'], ['id' => 'Old', 'name' => 'Old', 'folders' => [$f('domains/Old')]]]];
    try {
        $GLOBALS['rs'] = ['state' => $state, 'data' => "$tmp/data", 'job_file' => "$tmp/job.json"] + $saved;
        unset($GLOBALS['rs']['pulled_paths']);
        $to = fn (string $u): mixed => rspTarget(['kind' => 'ticket', 'id' => 'x', 'units' => [$u], 'pair' => []], $u, 'zz-pool', '20261223-085301', ['shares_ini' => []])['path'];
        same('partner app place: a fetch by a ticket - the app\'s dataset by its package, as a VM\'s; not known which one: none; a VM of an older state its folder', ['/mnt/user/appdata/jellyfin', null, null, '/mnt/user/domains/sub/Below', '/mnt/user/domains/Old'],
            [$to('app:Jellyfin'), $to('app:Which'), $to('app:Nobody'), $to('vm:Below'), $to('vm:Old')]);
        // fetched before 2.0.2: its journal has no place
        rsPrivateDir("$tmp/data");
        $id = '20261223-085301-aa01';
        rsPrivateDir("$tmp/data/$id");
        $ds = 'zz-pool/UnraidSecretaryOffice-restored/app-Jellyfin.restored-20261223-085301';
        file_put_contents("$tmp/data/$id/journal.json", json_encode(['id' => $id, 'kind' => 'partner', 'what' => 'Jellyfin', 'target' => ['pair' => 't1', 'unit' => 'app:Jellyfin', 'dataset' => $ds, 'path' => null], 'result' => 'ok', 'steps' => [], 'created' => 1, 'finished' => 2,
            'pulled' => [['dataset' => $ds, 'pair' => 't1', 'partner' => 'Vault', 'unit' => 'app:Jellyfin', 'snap' => 'uso-backup-20261223-0440', 'time' => 1, 'mount' => null, 'path' => null]]]));
        $row = rsJournals()[0] ?? [];
        same('partner app place: … one fetched earlier gets it too - on its row and as a state to restore from', ['/mnt/user/appdata/jellyfin', '/mnt/user/appdata/jellyfin'], [$row['target']['path'] ?? null, rspPulled()[0]['path'] ?? null]);
    } finally {
        putenv($savedBin === false ? 'OFFICE_PARTNER_BIN' : "OFFICE_PARTNER_BIN=$savedBin");
        $GLOBALS['rs'] = $saved;
    }
    $node = testsNode();
    if ($node === '') {
        check('partner app place: node is missing here - skipped', true);
        hardeningRm($tmp);
        return;
    }
    $pull = fn (string $id, string $unit, ?string $path, string $snap): array => ['id' => $id, 'kind' => 'partner', 'result' => 'ok', 'target' => ['pair' => 't1', 'unit' => $unit, 'path' => $path, 'snap' => $snap]];
    file_put_contents("$tmp/in.json", json_encode(['state' => $state + ['shares_back' => [$f('appdata') + ['name' => 'appdata']], 'restores' => [], 'partners' => [], 'kept' => []], 'pulls' => [
        $pull('J1', 'app:Jellyfin', $row['target']['path'] ?? null, 'uso-backup-20261223-0440'), $pull('J2', 'share:appdata', '/mnt/user/appdata', 'uso-backup-20261223-0440'), $pull('J3', 'share:appdata', '/mnt/user/appdata', 'uso-backup-20261101-0440')]]));
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
globalThis.Office = { scope: () => T, t: T, el: () => ({}), store: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, sections: () => ({ places: () => [] }), has: () => false,
  fmt: { size: (b) => b + ' B', relative: (t) => 'rel ' + t, date: (t) => 'date ' + t } };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const r = OFFICE_DESK_TESTS.restore, x = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
r.setState(x.state);
console.log(JSON.stringify(x.pulls.map((p) => r.placesBack(p).map((u) => [u.path, u.snap]))));
JS);
    $o = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/restore/desk.js') . ' ' . escapeshellarg("$tmp/in.json") . ' 2>&1'), true);
    same('partner app place: the page - «Now to its place» for the app\'s own copy', [['/mnt/user/appdata/jellyfin', 'partner:J1:app:Jellyfin']], $o[0] ?? null);
    same('partner app place: … its share\'s copy of the run in which it was a dataset doesn\'t offer the empty place; an older copy may hold it', [['/mnt/user/appdata/a', '/mnt/user/appdata/b', '/mnt/user/appdata'], true],
        [array_column($o[1] ?? [], 0), in_array('/mnt/user/appdata/jellyfin', array_column($o[2] ?? [], 0), true)]);
    hardeningRm($tmp);
}

/** F10: after the first run that sent something the partners are asked by themselves, and until then the engine's record says what lies there */
function testPartnerSentUnseen(): void
{
    if (posix_geteuid() !== 0) {
        check('partner sent: root only — not run here', true);
        return;
    }
    $tmp = hardeningTmp('partner-sent-unseen');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [$A, , $id] = restorePartnerTestPair($tmp);
    $as = fn (string $code) => partnerTestAs($A, $A['pre'] . $code);
    $now = time();
    // asked $asked seconds ago with nothing there; a run ended $ran seconds ago; a fresh process of the agent ticks: is «ask again» wished for?
    $tick = fn (int $asked, ?int $ran, int $ok): mixed => $as('$id = "' . $id . '"; $now = ' . $now . '; @unlink(rspWantFile()); $lr = BACKUP_DATA_DIR . "/state/last-run.json"; @mkdir(dirname($lr), 0700, true); @unlink($lr);'
        . 'partnerDirReady(dirname(rspHeldFile($id))); partnerWritePrivate(rspHeldFile($id), ["v" => 1, "looked" => $now - ' . $asked . ', "tried" => $now - ' . $asked . ', "reachable" => true, "why" => null, "units" => ["place" => []], "unit_why" => []]);'
        . ($ran === null ? '' : 'file_put_contents($lr, json_encode(["run" => "x", "partner_ok" => ' . $ok . '])); touch($lr, $now - ' . $ran . ');')
        . '$GLOBALS["rspLaunched"] = time(); $GLOBALS["rspNext"] = 0; rspTick(); $w = is_file(rspWantFile()); @unlink(rspWantFile()); $GLOBALS["rspNext"] = 0; rspTick(); $again = is_file(rspWantFile()); @unlink(rspWantFile()); return [$w, $again];');
    same('partner sent: the first run the agent sees, ended after the last look - asked at once, and only once for it', [true, false], $tick(300, 60, 3));
    same('partner sent: … looked at since, nothing sent, or no run yet - not asked', [[false, false], [false, false], [false, false]], [$tick(60, 300, 3), $tick(300, 60, 0), $tick(300, null, 0)]);
    // the state meanwhile: by the engine's record, as long as the look is older
    $units = function (int $looked, bool $ok = true) use ($as, $id, $now): array {
        $run = ['partners' => [['id' => $id, 'name' => 'Vault']], 'done' => $ok ? [['id' => $id, 'unit' => 'place', 'snap' => 'uso-backup-20261223-0916', 'from' => null, 'bytes' => 1, 'seconds' => 1]] : [], 'skipped' => [], 'failed' => $ok ? [] : [['id' => $id, 'unit' => 'place', 'why' => 'recv_failed']]];
        $line = json_encode(['run' => '20261223-0916', 'started' => $now - 120, 'finished' => $now - 60, 'result' => 'ok', 'kopia' => ['done' => []], 'partner' => $run]) . "\n";
        $st = $as('$id = "' . $id . '"; @mkdir(rsUbData() . "/state", 0700, true); file_put_contents(rsUbData() . "/state/history.jsonl", ' . var_export($line, true) . ');'
            . 'partnerWritePrivate(rspHeldFile($id), ["v" => 1, "looked" => ' . $looked . ', "tried" => ' . $looked . ', "reachable" => true, "why" => null, "units" => ["place" => [], "share:appdata" => []], "unit_why" => []]); return rspState();');
        return array_column($st[0]['units'] ?? [], null, 'unit');
    };
    $u = $units($now - 300);
    same('partner sent: a unit a run brought there after the last look carries its time; one it did not send doesn\'t', [$now - 60, false], [$u['place']['sent'] ?? null, isset($u['share:appdata']['sent'])]);
    same('partner sent: … looked at since and nothing found, or the transfer failed - nothing claimed', [false, false], [isset($units($now - 10)['place']['sent']), isset($units($now - 300, false)['place']['sent'])]);

    // the page
    $base = json_decode((string) file_get_contents(__DIR__ . '/ui/states/restore.json'), true);
    $page = function (array $more) use ($base, $id): array {
        return ['partner_rows' => true, 'engine' => ['kopia' => false] + $base['engine'], 'kopia' => ['enabled' => false] + $base['kopia'], 'targets' => ['rows' => [], 'found' => [], 'unknown' => 0, 'plugged' => [], 'looked' => 1, 'kopia' => null],
            'offsite' => array_replace($base['offsite'] ?? newServerState()['offsite'], ['from' => 'settings', 'enabled' => false, 'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'off', 'last' => null, 'split' => false, 'parts' => []]]),
            'partners' => [['id' => $id, 'name' => 'Vault', 'kind' => 'pair', 'of' => null, 'expires' => null, 'looked' => 100, 'tried' => 100, 'reachable' => true, 'why' => null, 'looking' => false, 'pools' => null, 'old_known' => true, 'old_bytes' => null,
                'units' => [['unit' => 'place', 'snaps' => [], 'newest' => null, 'why' => null, 'known' => true] + $more]]]] + $base;
    };
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => ['none' => $page([]), 'sent' => $page(['sent' => 200])]], $lang);
        if ($r === null) {
            return;
        }
        $w = langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json");
        $has = fn (string $c, string $text): bool => in_array($text, $r['states'][$c]['move'], true);
        same("partner sent ($lang): «Onto a new server» - no copy known: said; sent since the last look: the partner's way, never «no copy outside»", [[true, false], [false, true], []],
            [[$has('none', $w['move.s3_only_here']), $has('none', str_replace('{names}', 'Vault', $w['move.s3_partner']))], [$has('sent', $w['move.s3_only_here']), $has('sent', str_replace('{names}', 'Vault', $w['move.s3_partner']))], $r['missing']]);
        $rows = fn (string $c): string => implode("\n", $r['states'][$c]['partners'][0][1]);
        $sent = str_replace('{when}', 'D200', $w['pt.sent'] ?? '?');
        same("partner sent ($lang): «At the partner» - its row and the tile say it too", [[true, false], [false, true], [$w['tile.partner_none'], str_replace('{n}', '1', $w['tile.partner_line']['one'])]],
            [[str_contains($rows('none'), $w['pt.none']), str_contains($rows('none'), $sent)], [str_contains($rows('sent'), $w['pt.none']), str_contains($rows('sent'), $sent)], [$r['states']['none']['partners'][0][0], $r['states']['sent']['partners'][0][0]]]);
    }
    hardeningRm($tmp);
}

/** What a partner says is checked where it is read: a number is 1 to 15 digits, anything else counts as not said */
function testPartnerNumbersChecked(): void
{
    $tmp = hardeningTmp('partner-numbers');
    $values = ['42' => '42', '0' => '0', '"17"' => '17', '"007"' => '7', '999999999999999' => '999999999999999', '-5' => '', '1.5' => '', '1e30' => '', '"123456789012345678901234567890"' => '', '"WARNINGS[$(touch hit)]"' => '',
        '"nosuchname"' => '', '"12\\n34"' => '', '" 5"' => '', '""' => '', 'null' => '', 'true' => '', '[1]' => '', '{"a":1}' => ''];
    $sh = "set -u; cd " . escapeshellarg($tmp) . '; UB_DATA=' . escapeshellarg("$tmp/d") . '; source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh') . " >/dev/null 2>&1\n";
    $run = function (string $body) use ($tmp, $sh): array {
        file_put_contents("$tmp/t.sh", $sh . $body . "\necho end\n");
        return explode("\n", trim((string) shell_exec('bash ' . escapeshellarg("$tmp/t.sh") . ' 2>&1')));
    };
    $body = '';
    foreach (array_keys($values) as $v) {
        $body .= 'echo "<$(partner_num ' . escapeshellarg('{"q":{"n":' . $v . '}}') . " '.q.n?')>\"\n";
    }
    same('partner numbers: 1 to 15 digits come through, without leading zeros - no text, no sign, no fraction, nothing longer, no second line', [...array_map(fn ($v) => "<$v>", array_values($values)), 'end'], $run($body));
    same('partner numbers: … no answer at all, a path that isn\'t there', ['<>', '<>', 'end'], $run('echo "<$(partner_num "" .x)>"; echo "<$(partner_num \'{"a":1}\' .b.c?)>"'));
    // the look when a partner is full: judged by this answer alone, also when an earlier one of the run was fine
    $engine = (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh');
    $fn = '';
    foreach (['partner_room_note', 'partner_full_look'] as $n) {
        $fn .= preg_match("/^$n\\(\\) \\{\n.*?^\\}\n/ms", $engine, $m) ? $m[0] : '';
    }
    $ask = function (string $quota) use ($run, $fn): string {
        return implode('/', $run($fn . 'declare -A PARTNER_ROOM=([a]="5|10") PARTNER_ASIDE=(); PF_WHY=""; WARNINGS=3; partner_ask() { PA_JSON=' . escapeshellarg('{"ok":true,"quota":' . $quota . '}') . '; return 0; }'
            . "\npartner_full_look a 'cannot receive: out of space'; echo \"\$?|\$PF_WHY|\${PARTNER_ROOM[a]}|\${PARTNER_ASIDE[a]:-}\""));
    };
    same('partner numbers: a full partner - its quota by sane numbers; with any of them out of shape nothing is reckoned and the earlier ones stay', ['0|refused_quota|99|100|7/end', '0|no_space|5|100|/end', ...array_fill(0, 5, '0|no_space|5|10|/end')],
        [$ask('{"used_bytes":99,"bytes":100,"aside_bytes":7}'), $ask('{"used_bytes":5,"bytes":100}'), $ask('{"used_bytes":"WARNINGS[$(touch hit)]","bytes":100}'), $ask('{"used_bytes":99,"bytes":"nosuchname","aside_bytes":-1}'),
         $ask('{"used_bytes":"123456789012345678901234567890","bytes":100}'), $ask('{"used_bytes":"99\\n1","bytes":100}'), $ask('{"used_bytes":99,"bytes":0}')]);
    check('partner numbers: nothing of it was more than text', !file_exists("$tmp/hit"));
    // every number out of a door's answer goes through that one reader
    $loose = array_filter(explode("\n", $engine), fn ($l) => preg_match('/jq -r .*(bytes|referenced|guid_n|size)\b.*<<<"\$(PA_JSON|d1|d2)"/', $l) && !str_contains($l, 'partner_num'));
    same('partner numbers: the engine reads none past it', [], array_values($loose));
    hardeningRm($tmp);
}

/** Mr. Restori's pages where only an earlier copy is left, where the partner's answer beats the old settings, and which moment was fetched */
function testPartnerOnlyOldPage(): void
{
    $tmp = hardeningTmp('partner-only-old');
    $f = fn (string $p): array => ['share' => explode('/', $p)[0], 'path' => "/mnt/user/$p", 'whole' => !str_contains($p, '/'), 'places' => [], 'containers' => [], 'offsite' => [], 'taken' => false, 'protection' => null, 'protection_note' => null, 'snaps' => 0, 'exists' => false, 'asleep' => false];
    $snap = fn (string $n, int $c): array => ['name' => $n, 'creation' => $c, 'referenced' => 9, 'used' => 0];
    $old = fn (int $c): array => [['stamp' => '20261222-0331', 'time' => 60, 'bytes' => 9, 'snaps' => [$snap('uso-backup-20261221-0331', $c)]]];
    $unit = fn (string $n, array $snaps, array $old = []): array => ['unit' => $n, 'known' => true, 'why' => null, 'newest' => $snaps[0]['creation'] ?? null, 'snaps' => $snaps] + ($old ? ['old' => $old] : []);
    $chip = fn (string $u, int $n, ?array $old): array => ['id' => 't1', 'name' => 'Vault', 'unit' => $u, 'newest' => $n ? 50 : null, 'n' => $n] + ($old ? ['old' => $old] : []);
    $app = ['id' => 'web', 'name' => 'web', 'path' => '/b/apps/web', 'folders' => [$f('media/web')], 'shares' => [], 'unit_holds' => null, 'at_partner' => [$chip('share:media', 0, ['n' => 1, 'newest' => 40])], 'templates' => [], 'compose' => null, 'dumps' => [], 'sqlite' => [], 'nextcloud' => [],
        'own_backups' => [], 'containers' => [], 'present' => false, 'needs' => [], 'stale' => false, 'immich' => false, 'db_only' => false, 'kopia' => [], 'time' => 5, 'result' => 'ok', 'type' => 'template'];
    $vm = ['id' => 'Win', 'name' => 'Win', 'path' => '/b/vms/Win', 'folders' => [$f('domains/Win')], 'unit_holds' => ['/mnt/user/domains/Win'], 'unit_ds' => '/mnt/user/domains/Win', 'at_partner' => [], 'disks' => [], 'disks_else' => false, 'kopia' => [], 'needs' => [], 'state' => 'missing', 'time' => 5,
        'xml' => 'x.xml', 'uuid' => 'u', 'nvram' => [], 'tpm' => false, 'snapshotdb' => false, 'autostart' => false, 'hostdev' => 0, 'stale' => false];
    $ticket = fn (array $units): array => ['id' => 't1', 'name' => 'Vault', 'kind' => 'ticket', 'of' => 'OldBox', 'expires' => 99, 'looked' => 55, 'tried' => 55, 'reachable' => true, 'why' => null, 'looking' => false, 'pools' => [], 'old_known' => true, 'old_bytes' => null, 'units' => $units];
    $set = fn (array $shares, array $more = []): array => ['set' => $more + ['host' => 'OldBox', 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [], 'vm_partners' => (object) [], 'partners' => ['Vault'], 'targets' => [], 'shares' => $shares]];
    $media = ['name' => 'media', 'mode' => 'snapshot', 'partner' => true, 'partners' => ['Vault']];
    $state = fn (array $units, array $server, array $more = []): array => newServerState($more + ['partner_rows' => true, 'apps' => [$app], 'vms' => [], 'partners' => [$ticket($units)], 'run_time' => 5, 'offsite' => array_replace(newServerState()['offsite'], ['from' => 'packages']), 'server' => $server]);
    // the share is there only as an earlier copy
    $left = $state([$unit('place', [$snap('uso-backup-20261223-0331', 50)]), $unit('share:media', [], $old(40))], $set([$media]));
    // a server of its own, the pair has only earlier copies - the backup place's too
    $here = json_decode((string) file_get_contents(__DIR__ . '/ui/states/restore.json'), true);
    $here = ['partner_rows' => true, 'engine' => ['kopia' => false] + $here['engine'], 'kopia' => ['enabled' => false] + $here['kopia'], 'targets' => ['rows' => [], 'found' => [], 'unknown' => 0, 'plugged' => [], 'looked' => 1, 'kopia' => null],
        'offsite' => array_replace($here['offsite'] ?? newServerState()['offsite'], ['from' => 'settings', 'enabled' => false, 'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'off', 'last' => null, 'split' => false, 'parts' => []]]),
        'partners' => [['kind' => 'pair', 'of' => null] + $ticket([$unit('place', [], $old(40))])]] + $here;
    // set to go to the partner, which answered to have nothing of it; the same with a second partner in the old settings that isn't asked here
    $nothing = [$unit('place', [$snap('uso-backup-20261223-0331', 50)]), $unit('share:media', []), $unit('vm:Win', [])];
    $said = $state($nothing, $set([$media, ['name' => 'domains', 'mode' => 'snapshot', 'partner' => false, 'partners' => []]], ['vm_partner' => ['Win'], 'vm_partners' => ['Win' => ['Vault']]]), ['vms' => [$vm]]);
    $two = $state($nothing, $set([['partners' => ['Vault', 'Attic']] + $media, ['name' => 'domains', 'mode' => 'snapshot', 'partner' => false, 'partners' => []]], ['partners' => ['Vault', 'Attic'], 'vm_partner' => ['Win'], 'vm_partners' => ['Win' => ['Attic']]]), ['vms' => [$vm]]);
    // fetched: the earlier copy only, while the newest is there to fetch; and the newest
    $row = fn (string $id, string $snap, ?string $from): array => ['id' => $id, 'kind' => 'partner', 'what' => 'media', 'result' => 'ok', 'finished' => 70, 'started' => 69, 'created' => 69, 'putback' => null, 'after' => [], 'target' => ['pair' => 't1', 'unit' => 'share:media', 'partner' => 'Vault', 'snap' => $snap, 'path' => '/mnt/user/media',
        'dataset' => 'cache/media.restored-20261223-070000'] + ($from ? ['old' => $from] : [])];
    $both = [$unit('place', [$snap('uso-backup-20261223-0331', 50)]), $unit('share:media', [$snap('uso-backup-20261223-0331', 50)], $old(40))];
    $share = ['name' => 'media', 'path' => '/mnt/user/media', 'exists' => true, 'snaps' => 0, 'pulled' => 0, 'at_partner' => [$chip('share:media', 1, ['n' => 1, 'newest' => 40])], 'old' => null, 'usb' => null, 'kopia' => null, 'folders_of' => [], 'vms' => [], 'whole_of' => [], 'protection' => null, 'protection_note' => null];
    $rowApp = ['at_partner' => [$chip('share:media', 1, ['n' => 1, 'newest' => 40])]] + $app;
    $pulled = fn (array $rows): array => $state($both, $set([$media]), ['apps' => [$rowApp], 'shares_back' => [$share], 'restores' => $rows]);
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => ['left' => $left, 'here' => $here, 'said' => $said, 'two' => $two, 'old' => $pulled([$row('J1', 'uso-backup-20261221-0331', '20261222-0331')]), 'new' => $pulled([$row('J2', 'uso-backup-20261223-0331', null)])]], $lang);
        if ($r === null) {
            return;
        }
        same("partner only old ($lang): every word is there", [], $r['missing']);
        if ($lang !== 'en') {
            continue;
        }
        $s = $r['states'];
        $text = fn (string $c): string => implode("\n", $s[$c]['move']);
        same('partner only old: «Onto a new server» - the share isn\'t lost, never «not there», the earlier copy named with its date and fetched from its row', [[], false, 2, true],
            [$s['left']['facts']['lostShares'], str_contains($text('left'), 'not at Vault') || str_contains($text('left'), 'no copy outside') || str_contains($text('left'), 'There is no copy'),
             count(preg_grep('/^- .*media: at Vault, from D40$/', $s['left']['move'])), (bool) preg_match('/media\nonly an earlier copy, from D40\n\[Pull/', $text('left'))], $text('left'));
        same('partner only old: … its app\'s row says it and fetches that copy; the tile counts it as what it is', [true, true, '1 unit of OldBox'],
            [str_contains(implode("\n", $s['left']['apps']['web']), 'Vault has only an earlier copy of'), (bool) preg_grep('/^\[.*Vault/', $s['left']['apps']['web']), $s['left']['partners'][0][0]], implode("\n", $s['left']['apps']['web']));
        same('partner only old: here, the backup place only as an earlier copy - the partner\'s way, never «I know of no copy»; the tile', [false, true, 'only 1 earlier copy'],
            [str_contains($text('here'), 'I know of no copy'), (bool) preg_grep('/^- .*: at Vault, from D40$/', $s['here']['move']), $s['here']['partners'][0][0]], $text('here'));
        same('partner answered: it has nothing of what the old settings sent there - lost, though set; with another partner in the settings that wasn\'t asked: as set there', [[['media', 'domains'], ['Win']], [['domains'], []]],
            [[$s['said']['facts']['lostShares'], $s['said']['facts']['lostVms']], [array_values(array_diff($s['two']['facts']['lostShares'], ['media'])) ?: ['domains'], $s['two']['facts']['lostVms']]], $text('said'));
        check('partner answered: … never «every share and VM has a copy outside», nor «to a partner»', !str_contains($text('said'), 'Every share and VM') && !str_contains($text('said'), 'media: last copied'), $text('said'));
        $a = fn (string $c): string => implode("\n", $s[$c]['apps']['web']);
        same('partner fetched: the earlier copy - the row says which moment, and the newest is still offered; the newest - not offered again', [true, true, true, false],
            [str_contains($a('old'), 'from D40, out of an earlier copy'), str_contains($a('old'), '[Restore from Vault…]') || (bool) preg_match('/\[[^\]]*from Vault[^\]]*\]/', $a('old')), str_contains($a('new'), 'from D50'), (bool) preg_match('/\[[^\]]*from Vault[^\]]*\]/', $a('new'))], $a('old'));
        check('partner fetched: the share\'s row says it at «Swap it in…»', str_contains(implode("\n", $s['old']['shares']['media']), 'from D40, out of an earlier copy'), implode("\n", $s['old']['shares']['media']));
    }
    hardeningRm($tmp);
}

/** Smaller ones of the two reviews: names put aside in an older engine's runs, «I know, thanks» kept, Kopia's cache measured in a job, the old settings' partners by name */
function testPartnerReviewSmall(): void
{
    same('partner lacks: what was put aside or brought back beside, out of a run of an older engine - nobody\'s gap', [null, null, null, 'appdata/web'],
        [backupLeftPath('share:appdata', 'cache/appdata/web.aside-20261201-101010', 'web.aside-20261201-101010'), backupLeftPath('app:web', 'cache/appdata/web/x.putback-20261201-101010', 'x.putback-20261201-101010'),
         backupLeftPath('share:appdata', 'cache/appdata/web.restored-20261201-101010/db', 'web.restored-20261201-101010/db'), backupLeftPath('share:appdata', 'cache/appdata/web', 'web')]);
    $tmp = hardeningTmp('partner-small');
    $keep = array_intersect_key($GLOBALS, array_flip(['backupDeclineDir', 'backupKopiaCacheLaunch', 'backupKopiaCacheAsked']));
    $GLOBALS['backupDeclineDir'] = $tmp;
    backupDeclineWrite(['notice|partner_left' => ['value' => ['a1b2c3d4|docs/Fotos'], 'time' => 5], 'share|x|mode' => ['value' => 'off', 'time' => 5]]);
    backupDeclineKeepPlace();
    same('partner lacks: «I know, thanks» stays when Mr. Backupsy is let go, as the backup place\'s does; the other proposals go', ['notice|partner_left'], array_keys(backupDeclined()));
    // the cache: never measured by the agent itself
    $asked = [];
    @unlink(backupKopiaCacheFile());
    unset($GLOBALS['backupKopiaCacheAsked']);
    $GLOBALS['backupKopiaCacheLaunch'] = function (string $job, array $args) use (&$asked): void { $asked[] = [$job, end($args)]; };
    $dir = '/mnt/user/appdata/kopia/cache';
    same('kopia cache: not measured yet - unknown, a job asked for it, once', [null, null, [['backup-kopia-cache', $dir]]], [backupKopiaCacheSize($dir), backupKopiaCacheSize($dir), $asked]);
    writeAtomic(backupKopiaCacheFile(), jsonEncode(['path' => $dir, 'bytes' => 7, 'time' => time() + 5]), 0600, 0, 0);
    same('kopia cache: … measured: its size; another folder\'s says nothing', [7, null], [backupKopiaCacheSize($dir), backupKopiaCacheSize("$dir-2")]);
    same('kopia cache: the job takes only a folder in a share', [1, 1, 1], [backupKopiaCacheJob(['/etc']), backupKopiaCacheJob(['/mnt/user/x/../../etc']), backupKopiaCacheJob([])]);
    @unlink(backupKopiaCacheFile());
    foreach (['backupDeclineDir', 'backupKopiaCacheLaunch', 'backupKopiaCacheAsked'] as $k) {
        unset($GLOBALS[$k]);
    }
    foreach ($keep as $k => $v) {
        $GLOBALS[$k] = $v;
    }
    // the twins of the order among labels
    check('order of labels: a copy that isn\'t whole counts as a reason on Mr. Restori\'s and Ms. Dustdevil\'s pages too', str_contains((string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js'), "(n.missed || []).length || (n.lacks || []).length) ? 0 : 1)")
        && str_contains((string) file_get_contents(OFFICE_WEB . '/desks/cleanup/desk.js'), '(n.missed || []).length || (n.lacks || []).length ? 0 :'));
    @mkdir("$tmp/server", 0700);
    file_put_contents("$tmp/server/settings.ini", "[partner \"a1b2c3d4\"]\nname = Vault\n[partner \"a1b2c3d5\"]\nname = Attic\n[share \"media\"]\nmode = snapshot\npartner = a1b2c3d4\npartner = a1b2c3d5\n[share \"docs\"]\nmode = snapshot\n[vm \"Win\"]\npartner = a1b2c3d5\n");
    $s = json_decode((string) json_encode(rsPackageSettings("$tmp/server")), true);
    same('the gone server\'s settings: to which partners, by their names', [['docs' => [], 'media' => ['Vault', 'Attic']], ['Win' => ['Attic']], ['Vault', 'Attic']], [array_column($s['shares'], 'partners', 'name'), $s['vm_partners'], $s['partners']]);
    // the texts: the quota first, and no word to remove a copy that may be the only good one
    foreach (['de' => ['Erhöhe zuerst die Obergrenze', 'erst, wenn die neuere'], 'en' => ['Raise the quota at the partner first', 'only once the newer one is complete']] as $l => $want) {
        $t = langFile(OFFICE_WEB . "/desks/backup/lang/$l.json")['warn_code.partner_quota_aside'];
        same("a full partner ($l): the quota first; the earlier copies only when the newer one is complete", [true, true], [strpos($t, $want[0]) !== false && strpos($t, $want[0]) < strpos($t, $want[1]), str_contains($t, $want[1])]);
    }
    hardeningRm($tmp);
}

/**
 * The restore tester's finding on 4952ede2: a dataset in a share was lost with it, the last run knows nothing of it any more - every older state
 * of the partner's copy, the earlier copy's too, names it by the record of its own run; put into place it is named, and the end isn't a plain «done»
 */
function testPartnerEveryState(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('partner-every');
    $ctx = goneServer($tmp);
    exec('rm -rf ' . escapeshellarg("$tmp/mnt/hazel/zzdom/.zfs"));
    $ctx['snaps'] = [];
    @mkdir("$tmp/place/server/shares", 0755, true);
    @mkdir("$tmp/ub/state", 0755, true);
    // the last run, after the loss: no dataset in it any more
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzdom 17G 96K /mnt/old/zzdom\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261204-1002', 'files' => [['path' => 'zfs-list.txt', 'run' => '20261204-1002']]]));
    $pid = 'aabbccdd';
    $line = fn (string $run, ?array $left): string => json_encode(['run' => $run, 'started' => 1, 'finished' => 2, 'result' => 'ok', 'kopia' => ['done' => []], 'partner' => ['partners' => [['id' => $pid, 'name' => 'OldNAS']],
        'done' => [['id' => $pid, 'unit' => 'share:zzdom', 'snap' => "uso-backup-$run", 'from' => null, 'bytes' => 1, 'seconds' => 1]], 'skipped' => [], 'failed' => []] + ($left === null ? [] : ['left_out' => $left])]) . "\n";
    $app = [['id' => $pid, 'unit' => 'share:zzdom', 'dataset' => 'old/zzdom/app', 'folder' => 'app']];
    file_put_contents("$tmp/ub/state/history.jsonl", $line('20261130-1000', null) . $line('20261201-1000', $app) . $line('20261202-1000', $app) . $line('20261204-1002', []));
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['ub_data' => "$tmp/ub"]);
    $c = ['old_shares' => $ctx['old_shares'] ?? "$tmp/place/server/shares"];
    $gaps = fn (string $run, ?string $pair = 'aabbccdd'): array => array_slice(array_values(rspUnitGaps($c, 'share:zzdom', "uso-backup-$run", [], $pair)), 0, 2);
    same('every state: two runs back - what it lacks, by that run\'s own record; the last one, after the loss: nothing', [[['app'], true], [['app'], true], [[], true]], [$gaps('20261201-1000'), $gaps('20261202-1000'), $gaps('20261204-1002')]);
    same('every state: a run whose record doesn\'t say, one that is in no history, a copy of another server - named by what other runs knew, never as a fact', [[['app'], false], [['app'], false], [['app'], false]],
        [$gaps('20261130-1000'), $gaps('20260901-1000'), $gaps('20261130-1000', null)]);
    same('every state: nobody ever knew one of that unit - no names, and not «nothing is missing»', [[], false], array_slice(array_values(rspUnitGaps($c, 'share:other', 'uso-backup-20260901-1000', [], $pid)), 0, 2));
    same('every state: … its row at the partner', [['lacks' => ['app']], [], ['lacks_maybe' => ['app']], []],
        [rspSnapLacks($c, [], $pid, 'share:zzdom', 'uso-backup-20261202-1000'), rspSnapLacks($c, [], $pid, 'share:zzdom', 'uso-backup-20261204-1002'), rspSnapLacks($c, [], $pid, 'share:zzdom', 'uso-backup-20261130-1000'), rspSnapLacks($c, [], $pid, 'share:other', 'uso-backup-20261130-1000')]);

    // fetched, and on its way into place
    $id = '20261204-103000-aa01';
    $ds = 'hazel/UnraidSecretaryOffice-restored/share-zzdom';
    $mnt = "$tmp/restored/OldNAS-share-zzdom";
    foreach (['app', 'plain', 'full'] as $d) {
        @mkdir("$mnt/$d", 0755, true);
    }
    file_put_contents("$mnt/full/a.txt", 'a');
    file_put_contents("$tmp/mounts", "$ds $mnt zfs ro 0 0\n");
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['restored_root' => "$tmp/restored", 'mounts_file' => "$tmp/mounts"]);
    rsPrivateDir(rsData());
    rsPrivateDir(rsDir($id));
    $pull = fn (string $run) => file_put_contents(rsDir($id) . '/journal.json', json_encode(['id' => $id, 'kind' => 'partner', 'what' => 'zzdom', 'target' => ['pair' => $pid, 'unit' => 'share:zzdom', 'dataset' => $ds, 'path' => '/mnt/user/zzdom', 'old' => '20261204-1002'],
        'result' => 'ok', 'steps' => [], 'created' => 1, 'finished' => 2, 'pulled' => [['dataset' => $ds, 'pair' => $pid, 'partner' => 'OldNAS', 'unit' => 'share:zzdom', 'snap' => "uso-backup-$run", 'time' => (int) rsRunTime($run), 'mount' => $mnt, 'path' => '/mnt/user/zzdom']]]));
    $plan = function () use ($ctx): array { $c = $ctx; return rsPlanFilesFor('/mnt/user/zzdom', '', '', false, ['kind' => 'share', 'id' => 'zz', 'name' => 'zz', 'vm_state' => null], '20261204-110000', $c); };
    $names = fn (array $list, string $k): ?string => array_column($list, 'params', 'key')[$k]['names'] ?? null;
    $pull('20261202-1000');
    $p = $plan();
    same('every state: into place after the loss - the folder is named before and in the result, and isn\'t laid down empty', ['app', 'app', true],
        [$names($p['notes'], 'note.files_ds_gaps'), $names($p['after'], 'note.files_ds_gaps'), in_array('app', $p['steps'][array_search('copy', array_column($p['steps'], 'do'), true)]['exclude'] ?? [], true)], json_encode($p['notes']));
    $pull('20261130-1000');
    $p = $plan();
    same('every state: … of a run without a record - named as what it was at other runs, with that run\'s day', ['app', (int) rsRunTime('20261202-1000')], [$names($p['notes'], 'note.files_empty_listed'), array_column($p['notes'], 'params', 'key')['note.files_empty_listed']['when'] ?? null]);
    check('every state: the end of a restore with such a gap is «with warnings», never a plain «done»', defined('RS_GAP_NOTES') && !array_diff(['note.files_ds_gaps', 'note.files_empty_listed', 'note.swap_ds_gaps', 'note.partner_gaps'], constant('RS_GAP_NOTES'))
        && str_contains((string) file_get_contents(OFFICE_DIR . '/agent/desks/restore.php'), "(\$warn || \$gap ? 'warnings' : 'ok')"));
    $GLOBALS['rs'] = $saved;

    // the small ones: words that must be there, in every language
    foreach (['de', 'en', 'it', 'fr', 'es'] as $l) {
        $b = langFile(OFFICE_WEB . "/desks/backup/lang/$l.json");
        same("small ones ($l): the default's hint for each kind of default is a sentence, not a key", [], array_values(array_filter(['local', 'kopia', 'partner', 'kopia_partner', 'kopia_usb', 'kopia_partner_usb'], fn ($k) => !isset($b["setup.new_chip_hint_$k"]))));
        check("small ones ($l): what was skipped is named", !array_filter((array) $b['partner.tile_skipped'], fn ($t) => !str_contains($t, '{list}')));
    }
    $de = implode("\n", array_map(fn ($f) => (string) file_get_contents($f), glob(OFFICE_WEB . '/desks/*/lang/de.json') ?: []));
    same('small ones (de): one word for it on both sides, and «du»', [0, 0], [substr_count($de, 'Kontingent'), substr_count($de, 'entfernen Sie selbst')]);
    hardeningRm($tmp);
}

/** Second review, F1 and N1: a door before 1.75 knows no `list` without a unit and says so with exit 2 - then the units are asked, as ever */
function testPartnerOlderDoor(): void
{
    if (posix_geteuid() !== 0) {
        check('partner older door: root only — not run here', true);
        return;
    }
    $tmp = hardeningTmp('partner-older-door');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [$A, , $id] = restorePartnerTestPair($tmp);
    $as = fn (string $code) => partnerTestAs($A, $A['pre'] . $code);
    partnerWritePrivate("$A[data]/partner/state.json", ['pairs' => [$id => ['answer' => ['v' => '1.75.0', 'array' => 'started']]]]);
    touch("$A[bin]/olddoor");
    $as('rspLookJob([]); return true;');
    $h = $as('return rspHeld("' . $id . '");');
    same('partner older door: «malformed» with exit 2 to the bare question - reachable, every unit asked and there, its earlier copies not known', [true, null, [1, 2, 1], null],
        [$h['reachable'] ?? null, $h['why'] ?? null, [count($h['units']['place'] ?? []), count($h['units']['share:appdata'] ?? []), count($h['units']['vm:Debian_VM'] ?? [])], $h['old'] ?? null], json_encode($h));
    unlink("$A[bin]/olddoor");
    rename("$A[flash]/$id.key", "$A[flash]/$id.away");
    $as('rspLookJob([]); return true;');
    same('partner older door: exit 2 without a word of the door\'s - our own: no key; what was known stays', [false, 'no_key', 2], [($k = $as('return rspHeld("' . $id . '");'))['reachable'] ?? null, $k['why'] ?? null, count($k['units']['share:appdata'] ?? [])]);
    rename("$A[flash]/$id.away", "$A[flash]/$id.key");
    // N1: an earlier copy of a unit with the longest name fits a ticket's question as it fits a pair's
    $long = 'share:' . str_repeat('a', 64) . '.old-20261223-0331-12';
    same('partner older door: the longest name of an earlier copy, by a ticket and by a pair - no «bad word»', ['no key for this ticket', 'no key for this pair'], [partnerTicketSsh([], 'list', [$long])[2], partnerSsh([], 'list', [$long])[2]]);
    hardeningRm($tmp);
}

/** Second review, F2 and N3: the run's record and the run's list together say what a share's copy is without; the row says what the dialog says */
function testPartnerGapsTogether(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('partner-gaps-both');
    foreach (["$tmp/place/server/shares", "$tmp/ub/state"] as $d) {
        @mkdir($d, 0755, true);
    }
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\n" . implode('', array_map(fn ($d) => "cache/$d 1G 1G /mnt/cache/$d\n", ['appdata', 'appdata/jellyfin', 'domains', 'domains/Off', 'domains/V', 'domains/V/data', 'docs', 'docs/Fotos'])));
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261223-0440', 'files' => [['path' => 'zfs-list.txt', 'run' => '20261223-0440']]]));
    $pid = 'aabbccdd';
    $line = fn (string $run, array $units, array $left): string => json_encode(['run' => $run, 'started' => 1, 'finished' => 2, 'result' => 'ok', 'kopia' => ['done' => []], 'partner' => ['partners' => [['id' => $pid, 'name' => 'Vault']],
        'done' => array_map(fn ($u) => ['id' => $pid, 'unit' => $u, 'snap' => "uso-backup-$run", 'from' => null, 'bytes' => 1, 'seconds' => 1], $units), 'skipped' => [], 'failed' => [], 'left_out' => $left]]) . "\n";
    $fotos = [['id' => $pid, 'unit' => 'share:docs', 'dataset' => 'cache/docs/Fotos', 'folder' => 'Fotos']];
    $all = ['share:appdata', 'share:domains', 'share:docs', 'vm:V', 'app:Jellyfin'];
    // two runs back Jellyfin wasn't a dataset of its own yet, one back it went as its own unit; the VM's inner one only the newest list knows
    file_put_contents("$tmp/ub/state/history.jsonl", $line('20261221-0440', array_diff($all, ['app:Jellyfin']), []) . $line('20261222-0440', $all, $fotos) . $line('20261223-0440', $all, $fotos));
    $GLOBALS['rs'] = ['ub_data' => "$tmp/ub"] + $saved;
    $state = ['apps' => [['name' => 'Jellyfin', 'folders' => [], 'unit_holds' => ['/mnt/user/appdata/jellyfin'], 'unit_ds' => '/mnt/user/appdata/jellyfin']], 'vms' => [['name' => 'V', 'folders' => [], 'unit_holds' => ['/mnt/user/domains/V'], 'unit_ds' => '/mnt/user/domains/V']]];
    $c = ['old_shares' => "$tmp/place/server/shares"];
    $gaps = function (string $unit, string $run) use (&$c, $state, $pid): array {
        $g = rspUnitGaps($c, $unit, "uso-backup-$run", $state, $pid);
        return [$g['names'], $g['sure'], $g['maybe'] ?? 'not said'];
    };
    same('partner gaps: the last run - what went as a unit of its own and what isn\'t backed up at all, though its record names neither; both sources together', [[['jellyfin'], true, []], [['Off', 'V'], true, []], [['Fotos'], true, []], [['data'], true, []]],
        [$gaps('share:appdata', '20261223-0440'), $gaps('share:domains', '20261223-0440'), $gaps('share:docs', '20261223-0440'), $gaps('vm:V', '20261223-0440')]);
    same('partner gaps: an older run - what went as its own unit in it is sure; what only the newest list knows may have been one', [[['jellyfin'], true, []], [['V'], true, ['Off']]], [$gaps('share:appdata', '20261222-0440'), $gaps('share:domains', '20261222-0440')]);
    same('partner gaps: … before Jellyfin was one: perhaps, never «nothing is missing»; what that run\'s record would have named (Fotos) wasn\'t there yet', [[['jellyfin'], false, []], [[], true, []]], [$gaps('share:appdata', '20261221-0440'), $gaps('share:docs', '20261221-0440')]);
    $rows = array_map(fn ($x) => rspSnapLacks($c, $state, $pid, $x[0], "uso-backup-$x[1]"), [['share:appdata', '20261223-0440'], ['share:domains', '20261222-0440'], ['share:appdata', '20261221-0440'], ['share:docs', '20261221-0440'], ['vm:V', '20261221-0440'], ['place', '20261223-0440']]);
    same('partner gaps: the row of each state says the same as the dialog; a VM\'s from a run that says nothing of it: perhaps', [['lacks' => ['jellyfin']], ['lacks' => ['V'], 'lacks_maybe' => ['Off']], ['lacks_maybe' => ['jellyfin']], [], ['lacks_maybe' => ['data']], []], $rows);
    $GLOBALS['rs'] = $saved;
    hardeningRm($tmp);
}

/** Second review, F3: the measuring of Kopia's cache never holds the array stop up - its marker names it, its `du` ends with it, nothing is left */
function testPartnerCacheStop(): void
{
    $sh = (string) file_get_contents(OFFICE_DIR . '/plugin/scripts/agent.sh');
    check('cache stop: agent.sh ends the job its marker names, with TERM', str_contains($sh, '"$RUN/cache.open"') && str_contains($sh, '"$f" != */cache.open'));
    check('cache stop: its marker and its result have their line in the RAM folder\'s audit', !array_filter(['cache.open', 'backup-kopia-cache.json'], fn ($n) => !array_filter(array_keys(RUNDIR_FILES), fn ($p) => preg_match('#^(?:' . $p . ')$#D', $n))));
    $tmp = hardeningTmp('partner-cache-stop');
    foreach (['run', 'pool/a'] as $d) {
        @mkdir("$tmp/$d", 0700, true);
    }
    file_put_contents("$tmp/pool/a/x", str_repeat('x', 100000));
    // the real job's inside, its `du` a stand-in that holds a folder of the pool open
    $code = 'define("AGENT_LIBRARY_ONLY", 1); require ' . var_export(OFFICE_DIR . '/agent/agent.php', true) . '; $GLOBALS["cacheRunDir"] = ' . var_export("$tmp/run", true) . '; $e = false;'
        . '$b = backupKopiaCacheDu(' . var_export("$tmp/pool", true) . ', ["sh", "-c", "cd ' . "$tmp/pool/a" . ' && echo \\$\\$ >' . "$tmp/du.pid" . '; exec sleep 60"], fn () => is_file(' . var_export("$tmp/stopping", true) . '), $e); file_put_contents(' . var_export("$tmp/said", true) . ', json_encode([$b, $e]));';
    $start = function () use ($code, $tmp): array {
        @unlink("$tmp/du.pid");
        @unlink("$tmp/said");
        $p = proc_open([PHP_BINARY, '-r', $code, 'agent.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$tmp/out", 'a'], 2 => ['file', "$tmp/out", 'a']], $pipes);
        for ($i = 0; $i < 100 && trim((string) @file_get_contents("$tmp/du.pid")) === ''; $i++) {
            usleep(100000);
        }
        return [$p, (int) trim((string) @file_get_contents("$tmp/du.pid"))];
    };
    $holds = fn (int $pid): bool => $pid > 1 && is_dir("/proc/$pid") && str_starts_with((string) @readlink("/proc/$pid/cwd"), "$tmp/pool");
    [$p, $du] = $start();
    $before = [$holds($du), is_file("$tmp/run/cache.open")];
    $t = microtime(true);
    shell_exec('bash -c ' . escapeshellarg('source ' . escapeshellarg(OFFICE_DIR . '/plugin/scripts/agent.sh') . '; STOP_WHY=array_stopping; RUN=' . escapeshellarg("$tmp/run") . '; LOG=' . escapeshellarg("$tmp/agent.log") . '; drill_release') . ' 2>&1');
    $took = microtime(true) - $t;
    usleep(200000);
    same('cache stop: at the array stop it ends within its three seconds, its `du` with it, the marker gone, nothing measured claimed', [[true, true], true, false, false, false, [null, true]],
        [$before, $took < 3.5, $holds($du), (bool) proc_get_status($p)['running'], is_file("$tmp/run/cache.open"), json_decode((string) @file_get_contents("$tmp/said"), true)], (string) @file_get_contents("$tmp/out") . (string) @file_get_contents("$tmp/agent.log"));
    proc_terminate($p, 9);
    proc_close($p);
    [$p, $du] = $start();
    touch("$tmp/stopping");
    for ($i = 0; $i < 50 && proc_get_status($p)['running']; $i++) {
        usleep(100000);
    }
    same('cache stop: … also by itself once the array is being stopped, should nobody tell it; and it doesn\'t begin then', [false, false, [null, true]],
        [$holds($du), is_file("$tmp/run/cache.open"), json_decode((string) @file_get_contents("$tmp/said"), true)]);
    proc_terminate($p, 9);
    proc_close($p);
    $keep = $GLOBALS['cacheRunDir'] ?? null;
    $GLOBALS['cacheRunDir'] = "$tmp/run";
    $e = false;
    $n = backupKopiaCacheDu("$tmp/pool", null, fn () => false, $e);
    same('cache stop: left alone it measures, and leaves no marker', [true, false, false], [is_int($n) && $n >= 100000, $e, is_file("$tmp/run/cache.open")]);
    $e = false;
    same('cache stop: the array already stopping - not begun', [null, true], [backupKopiaCacheDu("$tmp/pool", null, fn () => true, $e), $e]);
    if ($keep === null) {
        unset($GLOBALS['cacheRunDir']);
    }
    hardeningRm($tmp);
}

/** Second review, N2: a fetch of an earlier copy that breaks off after a long time protects it for a day from then on */
function testPartnerFetchMark(): void
{
    if (posix_geteuid() !== 0) {
        check('partner fetch mark: root only — not run here', true);
        return;
    }
    $tmp = hardeningTmp('partner-fetch-mark');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [, $B, $id] = restorePartnerTestPair($tmp);
    $ds = 'vault/' . PARTNER_PARENT . "/$id/share-appdata.old-20261005-0331";
    $z = json_decode((string) file_get_contents("$B[bin]/zfs.json"), true);
    $z['ds'][$ds] = ['used' => 700];
    $z['snaps']["$ds@uso-backup-20261004-0200"] = ['userrefs' => 0, 'used' => 10, 'written' => 10, 'creation' => 1791100000];
    $z['send_fail'] = true;
    $z['send_sleep'] = 3;
    file_put_contents("$B[bin]/zfs.json", json_encode($z));
    $mark = "$B[data]/partner/$id.fetch-share-appdata.old-20261005-0331";
    $t = time();
    $r = partnerTestDoor($B, 'send-back share:appdata.old-20261005-0331 uso-backup-20261004-0200', '', $id);
    clearstatcache();
    same('partner fetch mark: broken off - its day begins at the end, not at the start', ['send_failed', true], [end($r['err'])['why'] ?? null, (int) @filemtime($mark) >= $t + 3], $r['raw']);
    $z['send_fail'] = false;
    $z['send_sleep'] = 0;
    file_put_contents("$B[bin]/zfs.json", json_encode($z));
    $ram = "$B[run]/partner/" . basename($mark);
    touch($ram);                                    // begun with the door before 2.0.4, updated in the middle
    partnerTestDoor($B, 'send-back share:appdata.old-20261005-0331 uso-backup-20261004-0200', '', $id);
    clearstatcache();
    same('partner fetch mark: … fetched whole - gone, the one in RAM of the door before 2.0.4 too', [false, false], [is_file($mark), is_file($ram)]);
    hardeningRm($tmp);
}

/** Second review, N4: the Team Lead's card where a partner has only earlier copies */
function testPartnerKeepsAside(): void
{
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/caretaker/partner.js');
    $code = '';
    foreach (['/^const unitText = .*?;$/ms', '/^const keepsNone = .*$/m', '/^function theyKeep\\(.*?^}$/ms'] as $re) {
        $code .= (preg_match($re, $js, $m) ? $m[0] : '') . "\n";
    }
    check('partner card: what it says of my copies there comes from one place', str_contains($code, 'function theyKeep(') && str_contains($js, 'd.append(theyKeep(tk, x.they_keep_old || []));'));
    $node = testsNode();
    if ($node !== '' && str_contains($code, 'function theyKeep(')) {
        $say = 'const T = (k, p) => k + (p ? " " + JSON.stringify(p) : ""), fmt = { size: (b) => b + " B", date: (d) => "D" + d }; ' . $code
            . ' const old = [{ unit: "share:docs", when: 5 }, { unit: "place", when: null }], q = { aside_bytes: 7 };'
            . ' console.log(JSON.stringify([theyKeep({ units: { "share:docs": { snaps: 2 } } }, []), theyKeep({ units: { "app:web": { snaps: 1 }, "share:docs": { snaps: 0 } }, quota: q }, old), theyKeep({ units: { "share:docs": { snaps: 1 } }, quota: q }, [old[0]]),'
            . ' theyKeep({ units: {}, quota: q }, [old[0]]), theyKeep({ units: {}, quota: q }, []), theyKeep({ quota: { aside_bytes: 0 } }, [])]));';
        $r = json_decode((string) shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($say) . ' 2>&1'), true) ?? [];
        $keys = array_map(fn ($t) => preg_match_all('/partner\\.(?:they_keep\\w*|snaps_of|old_of)/', (string) $t, $m) ? $m[0] : [], $r);
        same('partner card: a unit of which only an earlier copy is left stands beside the others, by name and date; one with a newer copy only once; alone; only its size known; nothing at all',
            [['partner.they_keep', 'partner.snaps_of'], ['partner.they_keep', 'partner.snaps_of', 'partner.they_keep_old', 'partner.old_of'], ['partner.they_keep', 'partner.snaps_of'], ['partner.they_keep_old', 'partner.old_of'], ['partner.they_keep_aside'], ['partner.they_keep_none']], $keys, json_encode($r));
        check('partner card: … with its date', str_contains((string) ($r[1] ?? ''), 'D5') && str_contains((string) ($r[1] ?? ''), 'docs') && str_contains((string) ($r[1] ?? ''), 'partner.unit_place'), (string) ($r[1] ?? ''));
    }
    same('partner card: … in every language', [], array_values(array_filter(['de', 'en', 'it', 'fr', 'es'], fn ($l) => count(array_intersect_key(langFile(OFFICE_WEB . "/desks/caretaker/lang/$l.json"), array_flip(['partner.they_keep_aside', 'partner.they_keep_old', 'partner.old_of']))) !== 3)));
    // which ones: by Mr. Restori's last look
    if (posix_geteuid() !== 0) {
        return;
    }
    $tmp = hardeningTmp('partner-keeps-old');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [$A, , $id] = restorePartnerTestPair($tmp);
    $snap = fn (int $c): array => ['name' => 'uso-backup-20261004-0200', 'used' => 1, 'referenced' => 1, 'creation' => $c];
    $old = fn (string $u, string $stamp, int $c): array => ['unit' => $u, 'stamp' => $stamp, 'time' => 9, 'bytes' => 9, 'snaps' => [$snap($c)]];
    $r = partnerTestAs($A, $A['pre'] . 'partnerWritePrivate(rspHeldFile("' . $id . '"), ' . var_export(['v' => 1, 'looked' => 5, 'tried' => 5, 'reachable' => true, 'why' => null, 'units' => ['share:docs' => []], 'unit_why' => [],
        'old' => [$old('share:docs', '20261005-0331', 40), $old('share:docs', '20261006-0331', 50), $old('place', '20261005-0331', 30)]], true) . '); return array_column(partnerPublic()["pairs"], "they_keep_old", "id")["' . $id . '"] ?? null;');
    same('partner card: … each unit once, with the newest moment of its earlier copies', [['unit' => 'share:docs', 'when' => 50], ['unit' => 'place', 'when' => 30]], $r);
    hardeningRm($tmp);
}

/** Second interaction review, 6: the maintenance mode seen off again never turns a restore with a known gap into a plain «done» */
function testPartnerNextcloudGap(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('partner-nc-gap');
    rsPrivateDir("$tmp/data");
    $GLOBALS['rs'] = ['data' => "$tmp/data", 'job_file' => "$tmp/job.json"] + $saved;
    $end = function (string $id, array $after): ?string {
        rsPrivateDir(rsDir($id));
        $j = ['id' => $id, 'kind' => 'files', 'what' => 'Nextcloud', 'target' => [], 'result' => 'warnings', 'created' => 1, 'finished' => 2, 'after' => $after,
            'steps' => [['do' => 'copy', 'state' => 'ok'], ['do' => 'maintenance_off', 'state' => 'warning', 'note' => 'x']]];
        rsJournalWrite($j, false);
        rsnWrite($id, 1, ['state' => 'ok']);
        return rsJournal($id)['result'] ?? null;
    };
    same('nextcloud gap: its mode off again - «done» only without a gap one knows of', ['ok', 'warnings', 'ok'],
        [$end('20261223-101010-aa01', []), $end('20261223-101010-aa02', [['key' => 'note.files_ds_gaps', 'params' => ['names' => 'data']]]), $end('20261223-101010-aa03', [['key' => 'after.partner_drop', 'params' => []]])]);
    $GLOBALS['rs'] = $saved;
    hardeningRm($tmp);
}
