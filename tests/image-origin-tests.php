<?php
declare(strict_types=1);

/*
 * Ms. Dustdevil (2.1.2, K27): an image built on this server is never called «can be pulled again», Mr. Restori's drill is
 * never called a backup, and a build cache nobody asked Docker about yet is said, with a button. Fixtures only: no Docker asked.
 */

function testImageOrigin(): void
{
    $id = 'sha256:' . str_repeat('a', 64);
    $far = 'nginx@sha256:' . str_repeat('b', 64);
    same('image: a registry\'s digest - downloadable; none - built here; Docker\'s containerd store (the digest is the image\'s own id) - not known',
        [true, false, false, null], [clImagePull($id, ['nginx:1'], json_encode([$far])), clImagePull($id, ['mine:1'], '[]'), clImagePull($id, ['mine:1'], 'null'),
         clImagePull($id, ['mine:1'], json_encode(["mine@$id"]))]);
    same('image: no name, no answer, an odd one - not known', [null, null, null], [clImagePull($id, [], '[]'), clImagePull($id, ['mine:1'], ''), clImagePull($id, ['mine:1'], '<no value>')]);
    $img = fn (string $i, ?bool $pull) => ['id' => $i, 'refs' => ["$i:1"], 'bytes' => 1, 'created' => 1, 'pull' => $pull];
    $old = $img('old', null);
    unset($old['pull']);
    $raw = ['docker' => ['ok' => true, 'containers' => [], 'volumes' => [], 'by_id' => ['far' => $img('far', true), 'mine' => $img('mine', false), 'old' => $old]],
            'templates' => [], 'stacks' => ['list' => []]];
    same('image: her rows carry it', ['far' => true, 'mine' => false, 'old' => null],
        array_column(array_filter(clDockerEntries($raw, ['build' => null], fn () => false), fn ($e) => $e['kind'] === 'image'), 'pull', 'image_id'));
}

function testCleanupBusyWords(): void
{
    $h = fn (string $holder, string $mode = '') => clBusyWhat(['holder' => $holder, 'mode' => $mode]);
    same('the lock\'s holder in her words: a drill, a restore, a folder made a dataset and back, a backup, a check, the setup, nobody', ['drill', 'restore', 'convert', 'convert', 'backup', 'work', 'work', 'work', null],
        [$h('restore', 'drill'), $h('restore', 'app'), $h('restore', 'make_dataset'), $h('restore', 'make_folder'), $h('backup', 'backup'), $h('check', 'check'), $h('setup'), $h('other'), clBusyWhat(null)]);
}

function testCleanupImagePage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('cleanup images page: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('image-page');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, t) => ({ tag, className: cls || '', textContent: t == null ? '' : String(t), children: [], dataset: {}, style: {}, appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {}, addEventListener() {} });
const any = new Proxy(function () {}, { get: (t, k) => (k === Symbol.toPrimitive ? () => '' : any), apply: () => any });
const own = { scope: () => T, t: T, el, fmt: { size: (b) => `${b} B`, relative: (t) => `R${t}`, date: (t) => `D${t}` }, has: () => true, store: () => null, storeJson: () => null, agent: { running: true }, config: { host: 'me' }, desks: new Map(),
  chip: (t) => el('span', 'chip', t) };
globalThis.Office = new Proxy(own, { get: (t, k) => (k in t ? t[k] : any) });
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const c = OFFICE_DESK_TESTS.cleanup;
const text = (n) => (typeof n === 'string' ? n : n ? [n.textContent, ...n.children.map(text)].join(' ') : '');
const key = (n) => text(n).trim().split(' {')[0];
const img = (name, pull, refs = [name]) => ({ id: name, kind: 'image', name, refs, pull, category: 'unused', used_by: [], notes: [] });
const say = (...l) => c.imageLines(l).map(key);
const none = { list: [] };
const docker = (build, more = {}) => ({ templates: none, stacks: none, appdata: none, vms: none, scripts: none, docker: { ok: true, enabled: true, list: [], build, ...more } });
const out = { far: say(img('a', true)), mine: say(img('b', false)), all: say(img('a', true), img('b', false), img('c', null)), old: say(img('d', undefined)), dangling: say(img('e', null, [])),
  names: text(c.imageLines([img('b', false), img('f', false)])[0]) };
c.setState(docker({ at: null, fail: null, run: null }));
out.never = [text(c.dockerInfo()).includes('docker.build_never'), text(c.dockerInfo()).includes('docker.ask_now'), c.tileLine('docker')[0]];
c.setState(docker({ at: 5, size: 0, fail: null, run: null }, { cache_at: 5 }));
out.asked = [text(c.dockerInfo()).includes('docker.build_never'), c.tileLine('docker')[0]];
const why = (what) => { c.setState({ backup_running: true, busy_what: what }); return text(c.whyChip({ kind: 'appdata', why: null })).trim(); };
out.why = [why('drill'), why('backup'), why(undefined)];
console.log(JSON.stringify(out));
JS);
    $raw = (string) shell_exec(implode(' ', array_map('escapeshellarg', [$node, "$tmp/t.js", OFFICE_WEB . '/desks/cleanup/desk.js'])) . ' 2>&1');
    $r = json_decode($raw, true) ?: ['raw' => substr($raw, 0, 2000)];
    same('cleanup images page: «can be pulled again» only for what a registry has; built here and not known said apart; without a name - nothing',
        [['remove.images'], ['remove.images_built'], ['remove.images_built', 'remove.images_unknown', 'remove.images_rest'], ['remove.images_unknown'], []],
        [$r['far'] ?? $r, $r['mine'] ?? null, $r['all'] ?? null, $r['old'] ?? null, $r['dangling'] ?? null]);
    same('cleanup images page: the ones built here by name', 'remove.images_built {"n":2,"names":"b, f"}', $r['names'] ?? null);
    same('cleanup images page: Docker never asked about its build cache - said, a button, the tile «unknown»; asked - quiet',
        [[true, true, 'tile.cache_unknown'], [false, 'tile.none']], [$r['never'] ?? null, $r['asked'] ?? null]);
    same('cleanup page: a drill is no backup; an older agent - as before', ['⏸ why.drill', '⏸ why.backup', '⏸ why.backup'], $r['why'] ?? null);
    hardeningRm($tmp);
    // the lock can be a drill's: Kopia's advisor and Ms. Snapshotini name it too; Docker's own data: what was built here doesn't come back by pulling
    foreach (['en' => ['restore drill', 'built here'], 'de' => ['Übung', 'hier gebaute'], 'it' => ['esercitazione', 'costruite qui'], 'fr' => ['exercice de restauration', 'construites ici'], 'es' => ['ensayo de restauración', 'construidas aquí']] as $l => [$drill, $built]) {
        $w = fn (string $d): array => json_decode((string) file_get_contents(OFFICE_WEB . "/desks/$d/lang/$l.json"), true);
        $c = $w('cleanup');
        check("a drill is no backup at the advisor and Ms. Snapshotini; images built here are to be built again ($l)", str_contains($w('advisor')['errors.ad_backup_busy'], $drill) && str_contains($w('snapshot')['errors.vm_unlist_busy'], $drill)
            && str_contains($c['where.loc.docker_folder'], $built) && str_contains($c['where.loc.docker_img'], $built));
    }
}
