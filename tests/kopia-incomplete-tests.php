<?php
declare(strict_types=1);

/*
 * A Kopia snapshot whose upload broke off is no copy (1.99.14, engine 2.87.6). Up to then the office read a field Kopia's JSON
 * doesn't have, and the tests' own Kopias wrote that same wrong name. So here Kopia's own words are the measure:
 * fixtures/kopia/snapshot-list.json is `kopia snapshot list --all --json` of Kopia 0.23.1, untouched (2026-12-17, a throwaway
 * repository):
 *   /uso/docs    a whole one, then a newer one that stopped at an upload limit
 *   /uso/media   never whole: one ended by a signal, then the next upload's two checkpoints (same start, no description, size
 *                only in the root's summary)
 *   /uso/photos  whole; the half one before it Kopia removed itself
 */

/** Nothing of the office names the field Kopia doesn't have: what reads it takes every half snapshot for a whole one */
function testKopiaIncompleteName(): void
{
    $bad = [];
    foreach (['agent', 'backup', 'docs', 'plugin', 'public', 'src', 'tools'] as $d) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OFFICE_DIR . "/$d", FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && str_contains((string) file_get_contents($f->getPathname()), 'incompleteReason')) {
                $bad[] = substr($f->getPathname(), strlen(OFFICE_DIR) + 1);
            }
        }
    }
    same('kopia incomplete: Kopia\'s JSON says `incomplete` — the name it doesn\'t have stands nowhere in the product', [], $bad);
    $list = json_decode((string) file_get_contents(__DIR__ . '/fixtures/kopia/snapshot-list.json'), true);
    same('kopia incomplete: … as Kopia 0.23.1 wrote it (a whole one has no such field)', [null, 'limit reached', 'canceled', 'checkpoint', 'checkpoint', null],
        array_map(fn ($s) => $s['incomplete'] ?? null, $list));
}

/** The engine's readers on Kopia's real list: the sizes for the order, the setup's newest copies, the net below a run */
function testKopiaIncompleteEngine(): void
{
    $tmp = hardeningTmp('kopia-incomplete-engine');
    $sh = fn (string $script): string => trim((string) shell_exec('bash -c ' . escapeshellarg("UB_DATA=$tmp/data; source " . escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh')
        . ' >/dev/null 2>&1; source ' . escapeshellarg(OFFICE_DIR . '/backup/lib/parts.sh') . ' >/dev/null 2>&1;'
        . ' KOPIA_CONNECTED=yes KOPIA_USER=root KOPIA_HOST=kopia KOPIA_ID=root@kopia KOPIA_RUN_UID=0 KOPIA_CONTAINER=kopia; L=' . escapeshellarg(__DIR__ . '/fixtures/kopia/snapshot-list.json')
        . '; docker() { cat "$L"; }; timeout() { shift; "$@"; }; ' . $script) . ' 2>&1'));
    same('kopia incomplete: the order\'s sizes — a first upload still in checkpoints counts by what its root says (45 GB), not as 0',
        '/uso/docs=6000000 /uso/media=45097156608 /uso/photos=5000000',
        $sh('kopia_sizes_load; for k in $(printf "%s\n" "${!KSIZE[@]}" | LC_ALL=C sort); do printf "%s=%s " "$k" "${KSIZE[$k]}"; done'));
    same('kopia incomplete: the setup\'s newest copy is the newest whole one, though a half one is newer; never whole — no copy at all',
        ["/uso/docs|2026-12-17T00:25:46.92519197Z|6000000|6", '/uso/media|||', '/uso/photos|2026-12-17T00:25:47.538617027Z|5000000|5'],      // photos: 5 files, 3 of them read anew
        explode("\n", strtr($sh('kopia_sources_newest <"$L"'), "\x1f", '|')));
    same('kopia incomplete: all snapshots are asked for — with -n 1 the half one would hide the whole one', 'snapshot list --all --json',
        $sh('kopia_x() { echo "$*"; }; kopia_sources_json'));
    // the run of the half one: it stopped in the middle, no file was lost at the source
    $half = json_decode((string) file_get_contents(__DIR__ . '/fixtures/kopia/snapshot-list.json'), true);
    $half[1]['rootEntry']['summ'] = ['size' => 1000000, 'files' => 1] + $half[1]['rootEntry']['summ'];
    file_put_contents("$tmp/half.json", json_encode(array_map(function ($s) { $s['rootEntry']['summ']['files'] *= 10; $s['rootEntry']['summ']['size'] *= 100; return $s; }, $half)));
    same('kopia incomplete: … and the net below a run says nothing of a source that shrank', 'done',
        $sh("warn_code() { echo \"\$1\"; }; TS=20261217-0200; parts_net <$tmp/half.json; echo done"));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** Mr. Restori on Kopia's real list: what he offers, what his preview says, what his drill proves */
function testKopiaIncompleteRestori(): void
{
    $tmp = hardeningTmp('kopia-incomplete-restori');
    $dock = "$tmp/docker";
    file_put_contents($dock, "#!/bin/bash\n[[ \"\$1\" == top ]] && { echo 'PID UID COMMAND'; echo '7 0 kopia server start'; exit 0; }\n"
        . "for a in \"\$@\"; do [[ \"\$a\" == /uso/* ]] && p=\"\$a\"; done\n"
        . "[[ \"\$*\" == *' snapshot list '* ]] && jq -c --arg p \"\$p\" 'map(select(.source.path == \$p))' " . escapeshellarg(__DIR__ . '/fixtures/kopia/snapshot-list.json') . "\n"
        . "[[ \"\$*\" == *' show '* ]] && echo '{\"stream\":\"kopia:directory\",\"entries\":[{\"name\":\"a\",\"type\":\"d\",\"obj\":\"k0123456789abcdef0123456789abcdef\",\"summ\":{\"size\":1,\"files\":1}}]}'\nexit 0\n");
    chmod($dock, 0755);
    @mkdir("$tmp/restore", 0700);
    $had = [$GLOBALS['rs'] ?? null, $GLOBALS['drill'] ?? null, getenv('PATH')];
    putenv("PATH=$tmp:$had[2]");
    $k = ['enabled' => true, 'container' => 'kopia', 'running' => true, 'root' => '/uso', 'restore' => ['source' => "$tmp/restore", 'dest' => '/restore']];
    $share = fn (string $n) => ['name' => $n, 'mode' => 'kopia'];
    $ctx = ['fs' => [], 'zfs' => [], 'snaps' => [], 'asleep' => [], 'prefixes' => ['uso-backup-'], 'btrfs_dir' => '.btrfs-snap', 'mnt' => "$tmp/mnt", 'user' => "$tmp/mnt/user",
            'settings' => [], 'zfs_kept' => [], 'cfg' => ['docs' => ['shareUseCache' => 'only', 'shareCachePool' => 'maple']], 'disks' => [], 'shares_ini' => [], 'old_shares' => [], 'now' => []];
    $GLOBALS['rs'] = ['docker' => $dock, 'data' => "$tmp/data", 'job_file' => "$tmp/job.json", 'settings' => [], 'ctx' => $ctx,
                      'state' => ['kopia' => $k, 'apps' => [], 'vms' => [], 'shares' => [$share('docs'), $share('media'), $share('photos')]]];
    $GLOBALS['drill']['docker'] = $dock;
    $list = fn (string $s) => array_map(fn ($x) => [substr($x['id'], 0, 6), $x['incomplete']], rsKopiaList($s)['snapshots']);
    same('kopia incomplete: Mr. Restori\'s list — the half one says so, the whole one stands below it', [['1ac973', 'limit reached'], ['aac01e', '']], $list('docs'));
    same('kopia incomplete: … of an upload\'s checkpoints only the newest (a week of them would push the whole ones out of the list)', [['75b37d', 'checkpoint']], $list('media'));
    $plan = fn (string $id) => rsPlanKopiaPath(['mode' => 'stage'], '20261217-100000', $GLOBALS['rs']['state'], 'docs', $id, 'a')['source']['incomplete'] ?? null;
    same('kopia incomplete: … the preview of one knows it too', ['limit reached', ''], [$plan('1ac973321c8223e2391d649a50db982f'), $plan('aac01eca248e288cb3b5105cc697b8f0')]);
    check('kopia incomplete: … and says it', str_contains((string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js'), "p.source.incomplete ? T('kr.incomplete')"));

    $step = fn (string $s) => ['do' => 'kopia', 'kind' => 'share', 'id' => $s, 'name' => $s, 'source' => $s];
    $j = drillJournalNew('20261217-100000-cdcd', ['scope' => 'now', 'deadline' => time() + 3600, 'steps' => [$step('docs'), $step('media'), $step('photos')]]);
    @mkdir(dirname(drillDir($j['id'])), 0700, true);
    rsPrivateDir(drillDir($j['id']));
    @mkdir(rsDir($j['id']), 0700, true);           // its heartbeat writes the journal there (every 2 s: only when the test is slow)
    $drill = function (int $i) use (&$j, $k, $tmp, $ctx): array {
        $env = ['kopia' => $k, 'uid' => 0, 'base' => "$tmp/none", 'ctx' => $ctx, 'kopia_left' => 1 << 20, 'kopia_until' => hrtime(true) / 1e9 + 600, 'shares' => 1];
        $r = drillDoKopia($j, $i, $env);
        return [$r['state'], $r['code'], $r['params']['run'] ?? null];
    };
    same('kopia incomplete: the drill proves the whole one and says that a newer one is half', ['warning', 'kopia_incomplete', '20261216-0200'], $drill(0));
    same('kopia incomplete: … a first upload still on its way — not checked yet: neither proven nor a warning', ['not_checked', 'kopia_none', null], $drill(1));
    [$GLOBALS['rs'], $GLOBALS['drill']] = [$had[0], $had[1]];
    putenv("PATH=$had[2]");
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * Kopia ended in the middle of an upload (its container stopped or updated: the image's init asks every process to end) keeps
 * what it has and ends with 0, like after a whole snapshot — only its last line says «partial» (0.23.1, seen so)
 */
function testKopiaPartialUpload(): void
{
    if (posix_getuid() !== 0) {
        check('kopia incomplete: backup.sh runs as root only — not run here', true);
        return;
    }
    $f = partsFixture('partial', ['shares' => ['kids' => 'snapshot', 'two' => 'snapshot', 'appdata' => 'snapshot', 'plain' => 'snapshot']]);
    $said = fn (string $how) => "Snapshotting root@kopia:/uso/x ...\nCreated {$how}snapshot with root k22974254316446c071e7dd08601c81fc and ID 7f7b4c07868b3991a6f3d67c7a18ccfc in 8s";
    file_put_contents("{$f['fake']}/once", $said('partial ') . "\n");
    file_put_contents("{$f['fake']}/whole", $said('') . "\n");
    // the first source's upload breaks off, the next one's is whole
    file_put_contents("{$f['fake']}/upload", 'if [[ -f "$FAKE/once" ]]; then cat "$FAKE/once"; mv "$FAKE/once" "$FAKE/was"; else cat "$FAKE/whole"; fi' . "\n");
    $f['night']();
    [, $out] = $f['run']();
    $s = $f['status']();
    $done = $s['kopia']['done'] ?? [];
    same('kopia incomplete: an upload that broke off is not offsite, though Kopia ended with 0 — the next source\'s whole one is',
        [false, true, 'errors', 1], [$done[0]['ok'] ?? null, $done[1]['ok'] ?? null, $s['result'] ?? null, $s['errors'] ?? null], $out);
    check('kopia incomplete: … said as what it is', str_contains($out, "Kopia snapshot of '{$done[0]['name']}' failed (the upload broke off - only a part of it is offsite, the next run goes on from there)"), $out);
    $f['night']();
    [, $out] = $f['run']();
    same('kopia incomplete: … the next run\'s whole one is offsite again', [[true, true], 'ok'], [array_column($f['status']()['kopia']['done'] ?? [], 'ok'), $f['status']()['result'] ?? null], $out);
    // 2.99.4: Kopia's output goes through a filter (kopia_log_cap) - its last word counts also when the filter is behind
    file_put_contents("{$f['tmp']}/bin/awk", "#!/bin/bash\nif [[ \"\$*\" == *keep=3* ]]; then sleep 0.7; fi\nexec " . trim((string) shell_exec('command -v awk')) . ' "$@"' . "\n");
    chmod("{$f['tmp']}/bin/awk", 0755);
    copy("{$f['fake']}/was", "{$f['fake']}/once");
    $f['night']();
    [, $out] = $f['run']();
    same('kopia incomplete: … also when the output\'s filter writes it late', [false, true], array_column($f['status']()['kopia']['done'] ?? [], 'ok'), $out);
    unlink("{$f['tmp']}/bin/awk");
    // the array being stopped ends Kopia the same way: interrupted like before, no failure
    file_put_contents("{$f['fake']}/upload", "sleep 0.1; printf 'mdState=\"STARTED\"\\nfsState=\"Stopping\"\\n' >\"\$FAKE/var.ini\"; cat \"\$FAKE/was\"\n");
    $f['night']();
    [, $out] = $f['run']();
    $s = $f['status']();
    same('kopia incomplete: … broken off by the array stop — the run ended by the stop, nothing counted as offsite, no error',
        ['aborted', [], 0], [$s['result'] ?? null, array_column($s['kopia']['done'] ?? [], 'name'), $s['errors'] ?? null], $out);
    exec('rm -rf ' . escapeshellarg($f['tmp']));
}
