<?php
declare(strict_types=1);

/*
 * J1 (2.1.2): Kopia's own keys on their way off this server unencrypted (agent/lib/kopiakeys.php) - where they lie, whom they go to, what the
 * setup, Mr. Backupsy's page and the Night Watchman say of it. All made up: no key file is read, here or there.
 */

/** settings.ini with appdata at one partner, as the tests below need it */
function kopiaKeysTestIni(string $file, string $more = ''): array
{
    file_put_contents($file, "[general]\ndumps_share = Ablage\n[kopia]\ncontainer = kopia\n[partner \"a1b2c3d4\"]\nname = Vault\naddress = 10.0.0.9\n[partner \"b1b2c3d4\"]\nname = Attic\naddress = 10.0.0.8\n"
        . "[share \"appdata\"]\nmode = kopia\npartner = a1b2c3d4\n[share \"Ablage\"]\nmode = snapshot\npartner = b1b2c3d4\n$more");
    return backupReadSettings($file);
}

/** Where the keys lie, and which way they go: the partner's dataset, the storeroom, the backup place, a USB disk of plain files */
function testKopiaKeysLook(): void
{
    $tmp = hardeningTmp('kopia-keys');
    $s = kopiaKeysTestIni("$tmp/settings.ini");
    $box = fn (array $env, string $src = '/mnt/user/appdata/kopia', string $dst = '/config'): array => ['Config' => ['Env' => $env], 'Mounts' => [['Source' => $src, 'Destination' => $dst], ['Source' => '/mnt/user', 'Destination' => '/data']]];
    $find = fn (?array $i, bool $there = true): ?array => kopiaKeysFind($s, fn () => $i, fn () => $there, []);
    $conf = 'KOPIA_CONFIG_PATH=/config/repository.config';
    $f = $find($box([$conf, 'KOPIA_PASSWORD=made-up-secret', 'B2_KEY=', 'TZ=Europe/Zurich']));
    same('kopia keys: the config folder by the container\'s own path; of its variables the names that hold a value',
        ['container' => 'kopia', 'share' => 'appdata', 'rel' => 'kopia', 'path' => 'appdata/kopia', 'env' => ['KOPIA_PASSWORD']], $f);
    check('kopia keys: … never the value', !str_contains((string) json_encode($f), 'made-up'));
    same('kopia keys: no path named - Kopia\'s own below its home, through the mapping', 'appdata/kopia/kopia', $find($box(['HOME=/app'], '/mnt/cache/appdata/kopia', '/app/.config'))['path'] ?? null);
    same('kopia keys: no file there and nothing in the template; Docker silent; the folder in the image, but a key in the template - nothing, nothing, the template alone', [null, null, [null, ['B2_KEY']]],
        [$find($box([$conf]), false), $find(null), (fn ($x) => [$x['path'], $x['env']])($find($box(['KOPIA_CONFIG_PATH=/other/repository.config', 'B2_KEY=x'])) ?? ['path' => 0, 'env' => 0])]);
    same('kopia keys: a sleeping disk is not woken - they count as there', 'appdata/kopia',
        kopiaKeysFind($s, fn () => $box([$conf], '/mnt/disk7/appdata/kopia'), function () { throw new RuntimeException('looked'); }, ['disk7' => true])['path'] ?? null);

    // where they go
    $plain = ['own' => false, 'stored' => null];
    $truth = ['partner' => ['a1b2c3d4' => ['share:appdata' => ['ok' => true, 'time' => 5]]], 'children' => []];
    $go = fn (array $place, array $find, array $truth, array $ended = []): array => array_map(fn ($p) => [$p['name'], $p['folder'], $p['env'], $p['got']], kopiaKeysPartners($s, $find, $place, $truth, $ended));
    same('kopia keys: the folder with its share to one partner, the template with the backup place to another; what really arrived',
        [['Vault', true, false, ['folder']], ['Attic', false, true, []]], $go($plain, $f, $truth));
    same('kopia keys: a pair that ended gets nothing', [['Attic', false, true, []]], $go($plain, $f, $truth, ['a1b2c3d4']));
    same('kopia keys: a dataset of its own stays here', [], $go(['own' => true, 'stored' => null], ['env' => []] + $f, ['children' => ['appdata/kopia']] + $truth));

    // the old folder in the storeroom goes on travelling
    @mkdir("$tmp/appdata/" . OFFICE_STOREROOM . '/run1/restore/abcd/kopia.before-dataset-20270101-010203', 0700, true);
    @mkdir("$tmp/appdata/kopia", 0700, true);
    $at = kopiaKeysPlace($f, $s, ['appdata/kopia'], ["$tmp/appdata/kopia"], []);
    $old = 'appdata/' . OFFICE_STOREROOM . '/run1/restore/abcd/kopia.before-dataset-20270101-010203';
    same('kopia keys: made a dataset of its own - the old folder is still in the storeroom', ['own' => true, 'stored' => $old], $at);
    same('kopia keys: … and goes along with the share', [['Vault', true, false, ['folder']]], $go($at, ['env' => []] + $f, ['children' => ['appdata/kopia']] + $truth));
    hardeningRm("$tmp/appdata/" . OFFICE_STOREROOM);
    same('kopia keys: … emptied - nothing left', ['own' => true, 'stored' => null], kopiaKeysPlace($f, $s, ['appdata/kopia'], ["$tmp/appdata/kopia"], []));

    // a USB disk with plain files
    $files = ['ab12cd34' => ['mode' => 'files', 'name' => 'Stick'], 'ef12cd34' => ['mode' => 'kopia', 'name' => 'Box']];
    $usb = fn (string $more, array $find, array $t): ?array => kopiaKeysUsb(kopiaKeysTestIni("$tmp/usb.ini", $more), $find, $t);
    same('kopia keys: a USB disk of plain files - the folder unless a rule leaves it out, the template in any case; a Kopia target: encrypted', [
        ['names' => ['Stick'], 'folder' => true, 'env' => true], ['names' => ['Stick'], 'folder' => false, 'env' => true], null, null],
        [$usb('', $f, $files), $usb("[share \"appdata\"]\nmode = kopia\nkopia_ignore = /kopia/\n", $f, $files), $usb("[share \"appdata\"]\nmode = kopia\nkopia_ignore = /kopia/\n", ['env' => []] + $f, $files),
         $usb('', $f, ['ef12cd34' => $files['ef12cd34']])]);
    hardeningRm($tmp);
}

/** «Change the keys» is said only to one whose copy really had them, once they go there no more, and until he says he did */
function testKopiaKeysPast(): void
{
    $tmp = hardeningTmp('kopia-keys-past');
    $was = $GLOBALS['backupDeclineDir'] ?? null;
    $GLOBALS['backupDeclineDir'] = $tmp;
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        $k = ['container' => 'kopia', 'share' => 'appdata', 'rel' => 'kopia', 'path' => 'appdata/kopia', 'env' => [], 'own' => false, 'stored' => null, 'usb' => null];
        $p = fn (array $got): array => [['id' => 'a1b2c3d4', 'name' => 'Vault', 'folder' => true, 'env' => false, 'got' => $got]];
        $say = fn (array $partners, array $more = []): array => array_map(fn ($x) => [$x['name'], $x['shares']], backupKopiaKeys($s, $more + $k + ['partners' => $partners], fn () => false)['past'] ?? ['none']);
        same('kopia keys past: set to go there, but nothing arrived - nothing noted, nothing said later', [[], [], false], [$say($p([])), $say([]), is_file("$tmp/declined.json")]);
        same('kopia keys past: arrived and still going - the way to keep them here comes first', [], $say($p(['folder'])));
        same('kopia keys past: they go there no more - now it is said, naming the share', [['Vault', ['appdata']]], $say([]));
        same('kopia keys past: Docker silent - nothing is known, nothing is claimed', null, backupKopiaKeys(['kopia' => ['container' => 'uso-no-such-box']], null, fn () => false));
        same('kopia keys past: Kopia moved its folder, the one before still lies there with its keys - not over', [],
            backupKopiaKeys($s, ['share' => 'system', 'rel' => 'kopia2', 'path' => 'system/kopia2'] + $k + ['partners' => []], fn ($sh, $rel) => "$sh/$rel" === 'appdata/kopia')['past']);
        $all = backupDeclined();
        backupDeclineWrite(['notice|kopia_keys_known' => ['value' => ['a1b2c3d4|past'], 'time' => 9]] + $all);
        same('kopia keys past: «Done, thanks» - quiet', [], $say([]));
        backupDeclineKeepPlace();
        same('kopia keys past: … letting Mr. Backupsy go keeps both notes', ['notice|kopia_keys_known', 'notice|kopia_keys_seen'], (function () { $x = array_keys(backupDeclined()); sort($x); return $x; })());
        $say($p(['folder']));
        same('kopia keys past: second time - they went there again and stopped again: said again', [['Vault', ['appdata']]], $say([]));
    } finally {
        if ($was === null) {
            unset($GLOBALS['backupDeclineDir']);
        } else {
            $GLOBALS['backupDeclineDir'] = $was;
        }
        hardeningRm($tmp);
    }
}

/** The Night Watchman: Kopia's keys among what a friend gets are news, even after «I know, thanks» to the friend's copies */
function testKopiaKeysWatchman(): void
{
    $tip = function (?array $keys): array {
        $seen = ['partner' => ['lines' => [], 'pairs' => ['a1b2c3d4' => ['name' => 'Vault', 'address' => '10.0.0.9', 'trust' => 'friend', 'sends' => true]], 'keys' => $keys ?? []]];
        $t = array_column(watchmanPosture([], $seen), null, 'id')['partner_friend'] ?? [];
        return [$t['p'] ?? null, $t['sig'] ?? null];
    };
    [$p0, $s0] = $tip(null);
    [$p1, $s1] = $tip(['a1b2c3d4' => ['path' => 'appdata/kopia', 'stored' => false, 'env' => ['KOPIA_PASSWORD']]]);
    same('watch kopia keys: what goes to which friend', [['appdata/kopia', 'Vault', 'KOPIA_PASSWORD', 'Vault'], false],
        [[$p1['keys'] ?? null, $p1['keys_names'] ?? null, $p1['env'] ?? null, $p1['env_names'] ?? null], isset($p0['keys']) || isset($p0['env'])]);
    check('watch kopia keys: … news beside what was known', $s0 !== null && $s0 !== $s1);
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $w = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/watchman/lang/$l.json"), true);
        check("watch kopia keys: said with its way out ($l)", str_contains($w['posture.partner_friend.keys'] ?? '', '{path}') && str_contains($w['posture.partner_friend.stored'] ?? '', '{names}') && str_contains($w['posture.partner_friend.env'] ?? '', '{env}'));
    }
}

/** The page: by the draft, before Apply - and what the row of Kopia's container claims */
function testKopiaKeysPage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('kopia keys page: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('kopia-keys-page');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, t) => ({ tag, className: cls || '', textContent: t == null ? '' : String(t), children: [], dataset: {}, style: {}, appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {}, addEventListener() {} });
globalThis.Office = { scope: () => T, t: T, el, fmt: { size: (b) => `${b} B`, relative: (t) => `R${t}`, date: (t) => `D${t}` }, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {},
  has: () => true, strings: {}, store: () => null, storeJson: () => null, agent: { running: true }, config: { host: 'me' }, desks: new Map(), place: (k, n) => n, keepInPlace: () => {}, sections: () => ({ places: () => [] }), dialog: () => {}, namesSome: (l) => l.join(', ') };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;
const ID = '2ec7accd';
const plan = JSON.parse(fs.readFileSync(process.argv[3], 'utf8')).plan;
const k = { container: 'Kopia', share: 'appdata', rel: 'kopia', path: 'appdata/kopia', env: [], own: false, stored: null, partners: [], usb: null, past: [], known: [] };
const said = (keys, ids, kids) => {
  b.setState({ kopia_keys: keys });
  S.plan = JSON.parse(JSON.stringify(plan));
  S.plan.shares.find((x) => x.name === 'appdata').children = kids;
  S.plan.shares.find((x) => x.name === 'appdata').partner_ok = true;
  b.setupDraftFromPlan();
  b.dset('share|appdata|mode', 'snapshot');
  b.dset('share|appdata|partner', ids);
  return b.keysLines(b.keysGo(S.plan)).map((t) => t.split(' {')[0].split(' ')[0]);
};
const out = { none: said(k, [], []), draft: said(k, [ID], []), own: said(k, [ID], ['cache/appdata/kopia']), stored: said({ ...k, own: true, stored: 'appdata/x' }, [ID], ['cache/appdata/kopia']),
  usb: said({ ...k, env: ['KOPIA_PASSWORD'], usb: { names: ['Stick'], folder: true, env: true } }, [], []), old: said(undefined, [ID], []) };
b.setState({ kopia_keys: { ...k, partners: [{ id: ID, name: 'Tower', folder: true, env: false, got: [] }] } });
out.now = b.keysLines(b.keysGo())[0];
console.log(JSON.stringify(out));
JS);
    $raw = (string) shell_exec(implode(' ', array_map('escapeshellarg', [$node, "$tmp/t.js", OFFICE_WEB . '/desks/backup/desk.js', OFFICE_DIR . '/tests/ui/states/post/backup.setup_get.json'])) . ' 2>&1');
    $r = json_decode($raw, true) ?: ['raw' => substr($raw, 0, 2000)];
    same('kopia keys page: going nowhere - quiet; put onto a partner in the draft - said before Apply; a dataset of its own - quiet; an older agent - quiet', [[], ['keys.goes'], [], []],
        [$r['none'] ?? $r, $r['draft'] ?? null, $r['own'] ?? null, $r['old'] ?? null]);
    same('kopia keys page: the old copy in the storeroom; a USB disk of plain files with the folder and the template', [['keys.stored'], ['keys.usb', 'keys.env']], [$r['stored'] ?? null, $r['usb'] ?? null]);
    check('kopia keys page: as it is set, with the way to keep it here', str_starts_with($r['now'] ?? '', 'keys.goes {"path":"appdata/kopia","share":"appdata","names":"Tower"} keys.way'), $r['now'] ?? '');
    hardeningRm($tmp);
}
