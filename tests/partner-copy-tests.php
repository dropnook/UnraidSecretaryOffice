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
out.sum = b.protSum([{ level: 'local', partners: ['Tower'], lacks: [{ name: 'Tower', list: ['Fotos'] }] }, { level: 'local', partners: ['Tower'] }]);
(0, eval)(fs.readFileSync(process.argv[4], 'utf8'));
const r = OFFICE_DESK_TESTS.restore;
const texts = (n) => (typeof n === 'string' ? [n] : [n.textContent, ...n.children.flatMap(texts)]).filter(Boolean);
const snap = (name, creation) => ({ name, creation, referenced: 5, used: 0 });
const box = r.partnerMoments({ id: ID, name: 'Tower' }, { unit: 'share:Archiv', snaps: [snap('uso-backup-2', 2)], old: [{ stamp: '20261223-0331', time: 9, bytes: 700, snaps: [snap('uso-backup-1', 1)] }] });
out.moments = texts(box).map((t) => t.trim()).filter((t) => /^(D\d|uso-|pt\.(newest|old_newest|old_head|old_size|unit_empty)|pt\.bring)/.test(t));
out.none = texts(r.partnerMoments({ id: ID, name: 'Tower' }, { unit: 'share:Archiv', snaps: [], old: [{ stamp: '20261223-0331', time: null, bytes: null, snaps: [snap('uso-backup-1', 1)] }] })).filter((t) => /^(pt\.(unit_empty|old_head)|uso-)/.test(t));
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
    check('protection in all: a copy that isn\'t whole is said beside the count', str_contains($r['sum'] ?? '', 'protection_sum_lacks {"n":1}'), $r['sum'] ?? '');
    same('restore old: the unit\'s moments, then the earlier copy with when and how big, its own moments, each with its button',
        ['D2', 'pt.newest', 'uso-backup-2', 'pt.bring', 'pt.old_head {"when":"D9"}', 'pt.old_size {"size":"700 B"}', 'D1', 'pt.old_newest', 'uso-backup-1', 'pt.bring'],
        array_map('trim', $r['moments'] ?? []));
    same('restore old: nothing whole there yet, only the earlier copy - both said; no time known: the stamp', ['pt.unit_empty', 'pt.old_head {"when":"20261223-0331"}', 'uso-backup-1'], $r['none'] ?? null);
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
