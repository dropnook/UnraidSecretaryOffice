<?php
declare(strict_types=1);

/*
 * «The office» panel at the Team Lead's (agent/lib/officeupdate.php): the running release's day and the last releases'
 * notes, read from the installed .plg on the flash (never GitHub).
 */

/**
 * 2026-12-06 (the owner: the release date beside the version, the last releases' notes behind one click):
 * officePluginDay(), officeReleaseNotesParse() on the real 1.98.0 .plg (tests/fixtures/office-notes/1.98.0.plg), an empty
 * block, no block, a release without parts, the repeated lines dropped, markers kept as plain text; officeReleaseInfo()
 * — a missing file, a .plg of another version (no day), the cache per file; the page builds text nodes only
 */
function testOfficeReleaseNotes(): void
{
    // the day from the plugin's version: with and without the second-release letter, nothing else
    same('notes: the day of 2026.12.05', '2026-12-05', officePluginDay('2026.12.05'));
    same('notes: the day of 2026.12.05a', '2026-12-05', officePluginDay('2026.12.05a'));
    same('notes: no day from odd versions', [null, null, null, null, null],
        array_map('officePluginDay', ['1.98.0', '2026.13.05', '2026.02.30', "2026.12.05\n", '2026.12.05ab']));

    // the real 1.98.0 .plg: eight releases newest first, each with its version, plugin version and day
    $plg = (string) file_get_contents(OFFICE_DIR . '/tests/fixtures/office-notes/1.98.0.plg');
    $p = officeReleaseNotesParse($plg);
    same('notes: the .plg\'s own versions', ['2026.12.05a', '1.98.0'], [$p['plugin'], $p['office']]);
    same('notes: the releases in the block, newest first',
        ['1.98.0', '1.97.3', '1.97.2', '1.97.1', '1.97.0', '1.96.1', '1.96.0', '1.95.8'], array_column($p['notes'], 'version'));
    same('notes: each release\'s day', ['2026-12-05', '2026-12-05', '2026-12-04', '2026-12-04', '2026-12-04', '2026-11-29', '2026-11-28', '2026-11-25'],
        array_column($p['notes'], 'day'));
    $first = $p['notes'][0];
    same('notes: 1.98.0\'s parts', ['New', 'Fixed'], array_column($first['sections'], 'title'));
    same('notes: 1.98.0\'s bullets', [2, 2], array_map(fn ($s) => count($s['lines']), $first['sections']));
    check('notes: a bullet as plain text, its XML entities decoded',
        $first['sections'][0]['lines'][0] === ['kind' => 'item', 'text' => 'Jack Streamer: after every real run, scheduled or started by hand, the disks it used or woke and parity go back to sleep once quiet for 30 s (on by default).']);
    $all = [];
    foreach ($p['notes'] as $r) {
        foreach ($r['sections'] as $s) {
            foreach ($s['lines'] as $l) {
                $all[] = $l['text'];
            }
        }
    }
    check('notes: the lines every release repeats are dropped',
        !preg_grep('/^Unraid Secretary Office \d|^Update from Unraid\'s Plugins page/', $all));
    $v196 = $p['notes'][6]['sections'][0]['lines'];
    same('notes: 1.96.0\'s list under a bullet', ['item', 'item', 'sub', 'sub', 'sub', 'item'], array_slice(array_column($v196, 'kind'), 0, 6));
    same('notes: «Changed» is a part too', ['Changed'], array_column($p['notes'][5]['sections'], 'title'));

    // an empty block, no block, no .plg text at all: no notes, never an error
    same('notes: an empty block', [], officeReleaseNotesParse("<!ENTITY version \"2026.12.05\">\n<CHANGES>\n\n</CHANGES>")['notes']);
    same('notes: no block', [], officeReleaseNotesParse('<!ENTITY version "2026.12.05">')['notes']);
    same('notes: nothing', ['plugin' => null, 'office' => null, 'notes' => []], officeReleaseNotesParse(''));

    // a release without parts (build.sh's default «Office x.y.z»), one without a plugin version, markers, an entity, a
    // continuation line, text before the first release (ignored), more than ten releases (the newest ten)
    $block = "before\n### 2.0.0 (2026.12.07)\n\nOffice 2.0.0\n- **bold** and `code` &amp; &lt;b&gt;\n  goes on\n"
        . "### 1.99.0\n\nUnraid Secretary Office 1.99.0\n\n## Fixed\n- one\n\nUpdate from Unraid's Plugins page. While a run is going, the update waits.\n";
    for ($i = 1; $i <= 12; $i++) {
        $block .= "### 1.90.$i (2026.11.3{$i})\n- n$i\n";
    }
    $q = officeReleaseNotesParse("<!ENTITY version \"2026.12.07\">\n<CHANGES>\n$block</CHANGES>");
    same('notes: at most ten releases', OFFICE_NOTES_MAX, count($q['notes']));
    same('notes: a release without parts: its lines under no title', [['title' => '', 'lines' => [
        ['kind' => 'text', 'text' => 'Office 2.0.0'], ['kind' => 'item', 'text' => 'bold and code & <b> goes on']]]], $q['notes'][0]['sections']);
    same('notes: a release without a plugin version: no day', ['1.99.0', null, null], [$q['notes'][1]['version'], $q['notes'][1]['plugin'], $q['notes'][1]['day']]);
    same('notes: … its part, the repeated lines gone', [['title' => 'Fixed', 'lines' => [['kind' => 'item', 'text' => 'one']]]], $q['notes'][1]['sections']);
    same('notes: a plugin version with an odd day: no day', [null], [$q['notes'][2]['day']]);

    // officeReleaseInfo(): the .plg on the flash (officePlgFile()); the day only when the .plg is the running version's
    $tmp = hardeningTmp('office-notes');
    $was = $GLOBALS['officePlgFile'] ?? null;
    try {
        $GLOBALS['officePlgFile'] = "$tmp/missing.plg";
        same('notes: no .plg: neither day nor notes', ['day' => null, 'notes' => []], officeReleaseInfo());
        $mine = "<!ENTITY version   \"2026.12.05a\">\n<!ENTITY office    \"" . AGENT_VERSION . "\">\n<CHANGES>\n### " . AGENT_VERSION
            . " (2026.12.05a)\n\n## New\n- x\n</CHANGES>\n";
        file_put_contents("$tmp/mine.plg", $mine);
        $GLOBALS['officePlgFile'] = "$tmp/mine.plg";
        $info = officeReleaseInfo();
        same('notes: the running version\'s .plg: its day and notes', ['2026-12-05', [AGENT_VERSION]], [$info['day'], array_column($info['notes'], 'version')]);
        file_put_contents("$tmp/other.plg", str_replace('"' . AGENT_VERSION . '"', '"0.0.1"', $mine));
        $GLOBALS['officePlgFile'] = "$tmp/other.plg";
        same('notes: another version\'s .plg (a dev-sync, a half update): its notes, no day', [null, 1], [officeReleaseInfo()['day'], count(officeReleaseInfo()['notes'])]);
        file_put_contents("$tmp/empty.plg", "<!ENTITY version \"2026.12.05\">\n<!ENTITY office \"" . AGENT_VERSION . "\">\n");
        $GLOBALS['officePlgFile'] = "$tmp/empty.plg";
        same('notes: a .plg without a block: only the day', ['day' => '2026-12-05', 'notes' => []], officeReleaseInfo());
        // the cache follows the file: a new .plg (an update) is read anew
        file_put_contents("$tmp/empty.plg", "<!ENTITY version \"2026.12.06b\">\n<!ENTITY office \"" . AGENT_VERSION . "\">\n<CHANGES>\n### 9.9.9\n- y\n</CHANGES>\n");
        touch("$tmp/empty.plg", time() + 5);
        same('notes: a changed .plg read anew', ['2026-12-06', ['9.9.9']], [officeReleaseInfo()['day'], array_column(officeReleaseInfo()['notes'], 'version')]);
        // the Team Lead follows a new .plg: the agent restarts before Unraid writes it (1.99.0 on nostromo)
        $scans = 0;
        $scan = function () use (&$scans) { $scans++; officeReleaseInfo(); };
        unset($GLOBALS['officePlgSeen']);
        same('notes: no look yet: nothing to follow', [false, 0], [caretakerPlgFollow($scan), $scans]);
        officeReleaseInfo();
        same('notes: the same .plg: no look anew', [false, 0], [caretakerPlgFollow($scan), $scans]);
        file_put_contents("$tmp/empty.plg", "<!ENTITY version \"2026.12.07\">\n<!ENTITY office \"" . AGENT_VERSION . "\">\n<CHANGES>\n### 9.9.10\n- z\n</CHANGES>\n");
        touch("$tmp/empty.plg", time() + 7);
        same('notes: a new .plg: one look anew, then quiet', [true, 1, false, 1], [caretakerPlgFollow($scan), $scans, caretakerPlgFollow($scan), $scans]);
        same('notes: … and it shows the new one', ['2026-12-07', '9.9.10'], [officeReleaseInfo()['day'], officeReleaseInfo()['notes'][0]['version']]);
        $tick = (string) file_get_contents(OFFICE_DIR . '/agent/desks/caretaker.php');
        check('notes: the minute tick follows the .plg', (bool) preg_match('/function caretakerTick\(\).*?caretakerPlgFollow\(\);.*?\n}/s', $tick));
        chmod("$tmp/empty.plg", 0);
        if (@file_get_contents("$tmp/empty.plg") === false) {           // root reads it anyway
            touch("$tmp/empty.plg", time() + 10);
            same('notes: an unreadable .plg: neither, no error', ['day' => null, 'notes' => []], officeReleaseInfo());
        }
        chmod("$tmp/empty.plg", 0600);
    } finally {
        if ($was === null) {
            unset($GLOBALS['officePlgFile']);
        } else {
            $GLOBALS['officePlgFile'] = $was;
        }
    }

    // the scan carries them; the page builds text nodes from the structure, never HTML
    $src = fn (string $f) => (string) file_get_contents(OFFICE_DIR . "/$f");
    check('notes: the Team Lead\'s scan carries the day and the notes',
        str_contains($src('agent/desks/caretaker.php'), "['day' => \$office['day'], 'notes' => \$office['notes']] = officeReleaseInfo();"));
    $js = $src('public/desks/caretaker/desk.js');
    $fn = substr($js, (int) strpos($js, 'function officeNotes('), 3000);
    check('notes: the page builds them as text (no innerHTML, no markup)', str_contains($fn, "el('li', '', l.text)") && !preg_match('/innerHTML|insertAdjacentHTML|outerHTML/', $fn));
    check('notes: never a call to GitHub for them', !str_contains(substr($src('agent/lib/officeupdate.php'), (int) strpos($src('agent/lib/officeupdate.php'), 'function officeReleaseNotesParse')), 'hostNet('));
}

/** The automatic update's three files in the data folder put aside for a test, its stand-ins around it; back afterwards */
function autoUpdateT(string $name): array
{
    $tmp = hardeningTmp("autoupdate-$name");
    $aside = [];
    foreach ([caretakerAutoUpdateFile(), caretakerAutoUpdateStateFile(), caretakerAutoUpdateResultFile()] as $f) {
        $aside[$f] = is_file($f) ? (string) file_get_contents($f) : null;
        @unlink($f);
    }
    @mkdir(DATA_DIR . '/caretaker', 0700, true);
    // the notify stand-in (its calls in <tmp>/notify.log) behind the centre's gate in a folder of the test's own
    file_put_contents("$tmp/notify", "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg("$tmp/notify.log") . "\n");
    chmod("$tmp/notify", 0755);
    @mkdir("$tmp/home", 0700, true);
    touch("$tmp/home/agent.json");
    $env = [];
    foreach (['OFFICE_NOTIFY_BIN' => "$tmp/notify", 'OFFICE_NOTIFY_STAMP' => "$tmp/notify.second", 'OFFICE_NOTIFY_HOME' => "$tmp/home"] as $k => $v) {
        $env[$k] = getenv($k);
        putenv("$k=$v");
    }
    officeNotifyCfgKeep(officeNotifySettings([]), "$tmp/home", null);
    // Unraid's `plugin` stand-in: `check` answers what <tmp>/latest says, `update` ends with <tmp>/update-exit; each call logged
    file_put_contents("$tmp/plugin", "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg("$tmp/plugin.log") . "\n"
        . "case \"\$1\" in\n  check) echo \"plugin: checking: \$2 ...\"; cat " . escapeshellarg("$tmp/latest") . "; echo 'Executing hook script: post_plugin_checks'; exit \$(cat " . escapeshellarg("$tmp/check-exit") . ");;\n"
        . "  update) echo \"plugin: updating: \$2\"; cat " . escapeshellarg("$tmp/update-out") . "; echo 'Executing hook script: post_plugin_checks'; exit \$(cat " . escapeshellarg("$tmp/update-exit") . ");;\nesac\n");
    chmod("$tmp/plugin", 0755);
    file_put_contents("$tmp/latest", "Executing hook script: pre_plugin_checks\nValidating unraid-secretary-office.plg update\n2026.12.07\n");
    file_put_contents("$tmp/check-exit", "0");
    file_put_contents("$tmp/update-out", "plugin: unraid-secretary-office.plg updated\n");
    file_put_contents("$tmp/update-exit", "0");
    return ['tmp' => $tmp, 'aside' => $aside, 'env' => $env];
}

function autoUpdateTEnd(array $t): void
{
    foreach ($t['aside'] as $f => $text) {
        @unlink($f);
        if ($text !== null) {
            file_put_contents($f, $text);
        }
    }
    foreach ($t['env'] as $k => $v) {
        putenv($v === false ? $k : "$k=$v");
    }
}

/** What the notify stand-in was asked, one line per notification */
function autoUpdateTNotified(array $t): array
{
    return array_values(array_filter(explode("\n", (string) @file_get_contents("{$t['tmp']}/notify.log"))));
}

/** A fake /proc: pid => its arguments */
function autoUpdateTProc(string $dir, array $procs): string
{
    exec('rm -rf ' . escapeshellarg($dir));
    foreach ($procs as $pid => $args) {
        @mkdir("$dir/$pid", 0700, true);
        file_put_contents("$dir/$pid/cmdline", implode("\0", $args) . "\0");
    }
    @mkdir($dir, 0700, true);
    return $dir;
}

/**
 * 2026-12-06 (the owner: «Automatisch aktualisieren», off by default, once a day at an hour, default 04:00; not while a
 * run, the mover, a parity check/sync, a rebuild, a stopped array or another plugin install; the success message its own
 * choice, off by default; a failure always told, once): the settings, the «not while» looks, one try a day on a stand-in
 * clock, the job with a stand-in `plugin` (nothing newer, an update, a failure, already running), and what is told
 */
function testOfficeAutoUpdate(): void
{
    $t = autoUpdateT('tick');
    try {
        // ---- the settings: off by default, 04:00, no success message; wrong types never «on»
        same('auto update: off by default, at 04:00, no message after an update', ['on' => false, 'hour' => 4, 'tell' => false], caretakerAutoUpdateSettings());
        same('auto update: wrong types are the defaults', ['on' => false, 'hour' => 4, 'tell' => false],
            caretakerAutoUpdateSettings(['on' => 'yes', 'hour' => 25, 'tell' => 1]));
        $refused = [];
        foreach ([['on' => 'true', 'tell' => false], ['on' => true], ['on' => true, 'tell' => false, 'hour' => 24], ['on' => true, 'tell' => false, 'hour' => '4']] as $r) {
            try {
                caretakerAutoUpdateSet($r);
                $refused[] = false;
            } catch (Problem $e) {
                $refused[] = $e->key === 'bad_request';
            }
        }
        same('auto update: a request that isn\'t exactly its shape is refused, nothing saved', [[true, true, true, true], false],
            [$refused, is_file(caretakerAutoUpdateFile())]);

        // ---- the «not while» looks
        $tmp = $t['tmp'];
        $plg = OFFICE_DIR . '/plugin/unraid-secretary-office.plg';
        $dir = '/usr/local/emhttp/plugins/' . OFFICE_PLUGIN;
        $var = fn (string $more = '') => file_put_contents("$tmp/var.ini", "fsState=\"Started\"\n$more") ? "$tmp/var.ini" : '';
        $busy = fn (array $procs = [], string $more = '', bool $mover = false, string $lock = '') => caretakerAutoUpdateBusy(['var' => $var($more),
            'proc' => autoUpdateTProc("$tmp/proc", $procs), 'plg' => $plg, 'mover' => fn (): bool => $mover, 'lock' => $lock ?: "$tmp/none.lock", 'self' => 1]);
        same('auto update: nothing in the way', null, $busy([100 => ['/usr/bin/php', "$dir/agent/agent.php", 'run'], 101 => ['bash', "$dir/scripts/agent.sh", 'supervise']]));
        file_put_contents("$tmp/stopped.ini", "fsState=\"Stopped\"\n");
        same('auto update: the array not started', 'array', caretakerAutoUpdateBusy(['var' => "$tmp/stopped.ini", 'proc' => "$tmp/proc", 'plg' => $plg]));
        same('auto update: a parity check, a paused one, a parity sync, a data disk rebuilt, a new disk cleared',
            ['parity', 'parity', 'parity', 'rebuild', 'rebuild'],
            [$busy([], "mdResyncPos=\"1000\"\nmdResyncAction=\"check P\"\n"), $busy([], "mdResyncPos=\"5\"\nmdResync=\"0\"\nmdResyncAction=\"check P Q\"\n"),
             $busy([], "mdResyncPos=\"1000\"\nmdResyncAction=\"recon P\"\n"), $busy([], "mdResyncPos=\"1000\"\nmdResyncAction=\"recon D5\"\n"),
             $busy([], "mdResyncPos=\"10\"\nmdResyncAction=\"clear\"\n")]);
        same('auto update: no resync going (position 0)', null, $busy([], "mdResyncPos=\"0\"\nmdResyncAction=\"check P\"\n"));
        same('auto update: Unraid\'s mover', 'mover', $busy([], '', true));
        // the .plg's own update guard: every job it holds an update up for, and only those
        $runs = [["/bin/bash", "$dir/backup/backup.sh", '--check'], ['/usr/bin/php', "$dir/agent/agent.php", 'job', 'restore', '20261008-125107-32f9'],
                 ['php', "$dir/agent/agent.php", 'job', 'embycache'], ['/usr/bin/php', "$dir/agent/agent.php", 'job', 'moverelli', 'dry', '--office'],
                 ['/bin/bash', "$dir/backup/setup.sh", '--plan'], ['php', "$dir/agent/agent.php", 'job', 'gather'],
                 ['/usr/bin/php', "$dir/agent/agent.php", 'job', 'backup-format', '5e5e0001'], ['/usr/bin/php', "$dir/agent/agent.php", 'job', 'hippocrash-exam', 'wake'],
                 ['/usr/bin/php', "$dir/agent/agent.php", 'ramjob', 'hippocrash-op', 'look']];
        same('auto update: a run of the office\'s — the .plg\'s own guard (backup, setup, restore, Jack Streamer\'s, Ms. Moverelli\'s, a new target\'s disk being formatted, Dr. Hippocrash\'s examination and his operation)',
            array_fill(0, count($runs), 'run'), array_map(fn ($a) => $busy([200 => $a]), $runs));
        same('auto update: … the update\'s own job is not one of them (the guard would hold it up itself)', null,
            $busy([200 => ['/usr/bin/php', "$dir/agent/agent.php", 'job', CT_AU_JOB]]));
        check('auto update: … the guard read from the installed .plg, the same line the update checks',
            str_contains(caretakerAutoUpdateJobsPattern($plg), "php $dir/agent/agent\\.php (job (restore|") && caretakerAutoUpdateJobsPattern("$tmp/none.plg") === caretakerAutoUpdateJobsPattern($plg));
        same('auto update: another plugin being installed or updated, Unraid\'s own check, from the web page too',
            ['plugin', 'plugin', 'plugin', null],
            [$busy([300 => ['/usr/bin/php', '-q', '/usr/local/sbin/plugin', 'install', 'https://example.com/x.plg']]),
             $busy([300 => ['/usr/bin/php', '-q', '/usr/local/sbin/plugin', 'check', 'unraid-secretary-office.plg']]),
             $busy([300 => ['/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin', 'update', 'ca.plg', 'nchan']]),
             $busy([300 => ['grep', 'plugin']])]);
        $fh = fopen("$tmp/held.lock", 'c');
        flock($fh, LOCK_EX);
        same('auto update: the update already running (its lock held)', 'running', $busy([], '', false, "$tmp/held.lock"));
        flock($fh, LOCK_UN);
        same('auto update: … its lock free again', null, $busy([], '', false, "$tmp/held.lock"));

        // ---- the tick on a stand-in clock: once a day, at the hour, never twice
        $day = mktime(0, 0, 0, 12, 7, 2026);
        $launched = 0;
        $why = null;
        $h = ['started' => $day - 86400, 'launch' => function () use (&$launched) { $launched++; }, 'busy' => function () use (&$why) { return $why; }];
        same('auto update: off — nothing at the hour', [null, 0], [caretakerAutoUpdateTick($day + 4 * 3600, $h), $launched]);
        file_put_contents(caretakerAutoUpdateFile(), json_encode(['on' => true, 'hour' => 4, 'tell' => false, 'later' => 'kept']));
        same('auto update: on — before the hour nothing', [null, 0], [caretakerAutoUpdateTick($day + 3 * 3600 + 3540, $h), $launched]);
        same('auto update: at 04:00 the job through atd', ['launched', 1], [caretakerAutoUpdateTick($day + 4 * 3600 + 30, $h), $launched]);
        same('auto update: the next minutes, a restart within the hour, the new agent after the update — never a second try', [[null, null, null], 1],
            [[caretakerAutoUpdateTick($day + 4 * 3600 + 90, $h), caretakerAutoUpdateTick($day + 4 * 3600 + 1800, ['started' => $day + 4 * 3600 + 1700] + $h),
              caretakerAutoUpdateTick($day + 4 * 3600 + 3500, $h)], $launched]);
        same('auto update: the next day at 04:00 again', ['launched', 2], [caretakerAutoUpdateTick($day + 86400 + 4 * 3600 + 10, $h), $launched]);

        // each «not while»: looked at again every minute of the hour; still in the way at its end — that day skipped, said
        // once with why, nothing started; the next day tried again
        $skips = [];
        foreach (['array', 'parity', 'rebuild', 'mover', 'run', 'plugin', 'running'] as $i => $w) {
            $why = $w;
            $at = $day + (2 + $i) * 86400 + 4 * 3600 + 5;
            $skips[] = [caretakerAutoUpdateTick($at, $h), caretakerAutoUpdateTick($at + 600, $h), caretakerAutoUpdateTick($at + 3540, $h),
                ((readJson(caretakerAutoUpdateStateFile()) ?? [])['skipped']['time'] ?? null) === $at + 3600,
                caretakerAutoUpdateTick($at + 3600, $h), caretakerAutoUpdateTick($at + 3660, $h), (readJson(caretakerAutoUpdateStateFile()) ?? [])['skipped'] ?? null];
        }
        same('auto update: each «not while» — looked at again within the hour, the day skipped only at its end, once, says why',
            array_map(fn ($w, $i) => [$w, $w, $w, false, $w, null, ['time' => $day + (2 + $i) * 86400 + 4 * 3600 + 5 + 3600, 'why' => $w]],
                ['array', 'parity', 'rebuild', 'mover', 'run', 'plugin', 'running'], range(0, 6)),
            $skips);
        same('auto update: … nothing started on those days', 2, $launched);
        $pub = caretakerAutoUpdatePublic();
        same('auto update: the page: the settings and the last day\'s skip', [true, 4, false, 'skipped', 'running'],
            [$pub['on'], $pub['hour'], $pub['tell'], $pub['last']['result'] ?? null, $pub['last']['why'] ?? null]);
        $why = null;
        same('auto update: the day after a skip tried again', ['launched', 3], [caretakerAutoUpdateTick($day + 9 * 86400 + 4 * 3600 + 5, $h), $launched]);
        // a short thing in the way (Tower, 2026-12-06: Mr. Backupsy's Kopia watch, a few seconds, started with the agent): the
        // next minute it goes — the same day, later in the hour
        $why = 'run';
        $short = $day + 12 * 86400 + 4 * 3600 + 3;
        $first = caretakerAutoUpdateTick($short, $h);
        $why = null;
        same('auto update: something short in the way at 04:00 — the update starts the next minute, the same day', [['run', 'launched'], 4],
            [[$first, caretakerAutoUpdateTick($short + 60, $h)], $launched]);
        // the hour went by while the office wasn't at work: said once, nothing started
        $late = $day + 10 * 86400 + 9 * 3600;
        same('auto update: the hour passed while the office was away — said once, nothing started, tomorrow again', [['away', null], 4],
            [[caretakerAutoUpdateTick($late, ['started' => $late - 60] + $h), caretakerAutoUpdateTick($late + 60, ['started' => $late - 60] + $h)], $launched]);
        same('auto update: … switched on after the hour with the office at work: nothing said, nothing started', [null, 4],
            [caretakerAutoUpdateTick($day + 11 * 86400 + 9 * 3600, $h), $launched]);
        same('auto update: the settings file keeps what it doesn\'t know', 'kept', (readJson(caretakerAutoUpdateFile()) ?? [])['later'] ?? null);
        same('auto update: no notification for any of that', [], autoUpdateTNotified($t));

        // ---- the job with a stand-in `plugin`
        $hj = ['plugin' => "$tmp/plugin", 'now' => $day + 4 * 3600, 'busy' => fn (): ?string => null, 'installed' => fn (): string => '2026.12.05a',
               'lock' => "$tmp/job.lock"];
        file_put_contents("$tmp/latest", "2026.12.05a\n");
        same('auto update job: nothing newer — only Unraid\'s check, nothing installed, nothing to tell', [0, ['check unraid-secretary-office.plg'], 'current'],
            [caretakerAutoUpdateJob($hj), file("$tmp/plugin.log", FILE_IGNORE_NEW_LINES), readJson(caretakerAutoUpdateResultFile())['result'] ?? null]);
        same('auto update: … nothing told', [null, []], [caretakerAutoUpdateTell($day), autoUpdateTNotified($t)]);
        unlink("$tmp/plugin.log");
        file_put_contents("$tmp/latest", "2026.12.07\n");
        same('auto update job: a newer release — check, then update; the result written', [0, ['check unraid-secretary-office.plg', 'update unraid-secretary-office.plg'],
            [AGENT_VERSION, '2026.12.05a', '2026.12.07', true, 'updated']],
            [caretakerAutoUpdateJob($hj), file("$tmp/plugin.log", FILE_IGNORE_NEW_LINES),
             array_values(array_intersect_key(readJson(caretakerAutoUpdateResultFile()) ?? [], array_flip(['result', 'from', 'plugin_from', 'plugin_to', 'done'])))]);
        // the success message: off by default — the update shows only in the panel
        same('auto update: «tell me» off — no message after an update, noted as dealt with', [null, [], true],
            [caretakerAutoUpdateTell($day), autoUpdateTNotified($t), (readJson(caretakerAutoUpdateResultFile()) ?? [])['told'] ?? null]);
        // … on: one message «Updated from x to y», with the release's notes and the link to «The office»
        file_put_contents(caretakerAutoUpdateFile(), json_encode(['on' => true, 'hour' => 4, 'tell' => true]));
        $res = readJson(caretakerAutoUpdateResultFile());
        $res['from'] = '0.9.0';
        unset($res['told']);
        file_put_contents(caretakerAutoUpdateResultFile(), json_encode($res));
        $was = $GLOBALS['officePlgFile'] ?? null;
        file_put_contents("$tmp/new.plg", "<!ENTITY version \"2026.12.07\">\n<!ENTITY office \"" . AGENT_VERSION . "\">\n<CHANGES>\n### " . AGENT_VERSION
            . " (2026.12.07)\n\n## New\n- the new thing\n\n### 0.9.0 (2026.12.05a)\n- the old thing\n</CHANGES>\n");
        $GLOBALS['officePlgFile'] = "$tmp/new.plg";
        try {
            $told = [caretakerAutoUpdateTell($day), caretakerAutoUpdateTell($day + 60)];
        } finally {
            if ($was === null) {
                unset($GLOBALS['officePlgFile']);
            } else {
                $GLOBALS['officePlgFile'] = $was;
            }
        }
        $sent = autoUpdateTNotified($t);
        same('auto update: «tell me» on — one message, once', [['updated', null], 1], [$told, count($sent)]);
        check('auto update: … «Updated from 0.9.0 to ' . AGENT_VERSION . '», normal, the notes of the new release (not the old one), the link to «The office»',
            str_contains($sent[0] ?? '', 'Updated from 0.9.0 to ' . AGENT_VERSION) && str_contains($sent[0] ?? '', ' -i normal')
            && str_contains($sent[0] ?? '', 'the new thing') && !str_contains($sent[0] ?? '', 'the old thing') && str_contains($sent[0] ?? '', '#/caretaker/office'), $sent[0] ?? '');

        // a failure: always told (whatever «tell me» says), once, with Unraid's reason; no second try that day
        file_put_contents(caretakerAutoUpdateFile(), json_encode(['on' => true, 'hour' => 4, 'tell' => false]));
        file_put_contents("$tmp/update-out", "The office is busy right now: a backup run, a restore or restore drill.\nUpdate the plugin once it is done.\nplugin: run failed: /bin/bash retval: 1\n");
        file_put_contents("$tmp/update-exit", "1");
        same('auto update job: Unraid\'s update fails — the reason kept (the .plg\'s last word and Unraid\'s, never a hook\'s line)', [1, 'failed', 'update',
            'Update the plugin once it is done. — plugin: run failed: /bin/bash retval: 1'],
            [caretakerAutoUpdateJob($hj), ...array_values(array_intersect_key(readJson(caretakerAutoUpdateResultFile()) ?? [], array_flip(['result', 'why', 'detail'])))]);
        $told = [caretakerAutoUpdateTell($day), caretakerAutoUpdateTell($day + 60)];
        $sent = autoUpdateTNotified($t);
        same('auto update: the failure told once, as a warning', [['failed', null], 2, true], [$told, count($sent), str_contains($sent[1] ?? '', ' -i warning')]);
        check('auto update: … with the reason and when it tries again', str_contains($sent[1] ?? '', 'Automatic update failed')
            && str_contains($sent[1] ?? '', 'plugin: run failed: /bin/bash retval: 1') && str_contains($sent[1] ?? '', 'tomorrow at 04:00'), $sent[1] ?? '');
        // Unraid's check fails (no network): told too, nothing installed
        unlink("$tmp/plugin.log");
        file_put_contents("$tmp/latest", "plugin: downloading: unraid-secretary-office.plg ...plugin: unraid-secretary-office.plg download failure: Network failure\n");
        file_put_contents("$tmp/check-exit", "1");
        same('auto update job: Unraid\'s check fails (as on Tower without github.com) — no update tried, Unraid\'s reason kept, not the hook\'s line',
            [1, ['check unraid-secretary-office.plg'], 'check', 'plugin: unraid-secretary-office.plg download failure: Network failure'],
            [caretakerAutoUpdateJob($hj), file("$tmp/plugin.log", FILE_IGNORE_NEW_LINES), readJson(caretakerAutoUpdateResultFile())['why'] ?? null,
             readJson(caretakerAutoUpdateResultFile())['detail'] ?? null]);
        same('auto update: … told', 'failed', caretakerAutoUpdateTell($day));
        // already running (its lock held): this start ends at once, `plugin` never asked
        unlink("$tmp/plugin.log");
        $fh = fopen("$tmp/job.lock", 'c');
        flock($fh, LOCK_EX);
        same('auto update job: already running — ends at once, Unraid not asked', [0, false], [caretakerAutoUpdateJob($hj), is_file("$tmp/plugin.log")]);
        flock($fh, LOCK_UN);
        fclose($fh);
        // the looks again at the job's start (seconds after the tick): skipped, nothing asked
        file_put_contents(caretakerAutoUpdateStateFile(), json_encode(['tried' => date('Y-m-d', $hj['now'])]));
        $ran = caretakerAutoUpdateJob(['busy' => fn (): ?string => 'mover'] + $hj);
        $st = readJson(caretakerAutoUpdateStateFile()) ?? [];
        same('auto update job: something in the way at its start — Unraid not asked, back to the tick (it looks again next minute)',
            [0, false, null, date('Y-m-d', $hj['now']), 'mover'], [$ran, is_file("$tmp/plugin.log"), $st['tried'] ?? null, $st['waiting'] ?? null, $st['wait_why'] ?? null]);
        // atd not there: the launch fails — a failure, told
        file_put_contents(caretakerAutoUpdateStateFile(), '{}');
        same('auto update: the launch fails — a failure, told', ['launch', 'failed'],
            [caretakerAutoUpdateTick($day + 20 * 86400 + 4 * 3600, ['launch' => function () { throw new Problem('atd_off'); }] + $h), caretakerAutoUpdateTell($day)]);

        // a job cut off in the middle (a reboot): «running» without its lock says nothing on the page; with it, «running»
        file_put_contents(caretakerAutoUpdateStateFile(), '{}');
        file_put_contents(caretakerAutoUpdateResultFile(), json_encode(['time' => $day, 'result' => 'running', 'from' => '1.0.0', 'done' => false]));
        $real = caretakerAutoUpdateLock();
        @mkdir(dirname($real), 0700, true);
        $fh = fopen($real, 'c');
        flock($fh, LOCK_EX);
        $held = caretakerAutoUpdatePublic()['last']['result'] ?? null;
        flock($fh, LOCK_UN);
        fclose($fh);
        same('auto update: «running» on the page only while the job holds its lock', ['running', null], [$held, caretakerAutoUpdatePublic()['last']]);

        // the job dies in the middle of `plugin update` (killed, a crash) without its LOCK_UN, while what `plugin` started lives
        // on — on Tower (2026-12-06) the agent the .plg restarts kept the job's lock open: no child inherits it, it goes with
        // the job, and the next day's try still runs
        file_put_contents(caretakerAutoUpdateFile(), json_encode(['on' => true, 'hour' => 4, 'tell' => false]));
        file_put_contents(caretakerAutoUpdateStateFile(), '{}');
        @unlink(caretakerAutoUpdateResultFile());
        file_put_contents("$tmp/plugin-dies", "#!/bin/bash\ncase \"\$1\" in\n  check) echo 2026.12.07;;\n"
            . "  update) sleep 60 </dev/null >/dev/null 2>&1 & echo \$! > " . escapeshellarg("$tmp/heir.pid") . "; kill -9 \$PPID; sleep 1;;\nesac\n");
        chmod("$tmp/plugin-dies", 0755);
        $code = 'define("AGENT_LIBRARY_ONLY", 1); define("OFFICE_WEB", ' . var_export(OFFICE_WEB, true) . '); require ' . var_export(OFFICE_DIR . '/agent/agent.php', true)
            . '; exit(caretakerAutoUpdateJob(["plugin" => ' . var_export("$tmp/plugin-dies", true) . ', "busy" => fn () => null, "installed" => fn () => "2026.12.05a"]));';
        $heir = 0;
        try {
            $p = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$tmp/die.out", 'a'], 2 => ['file', "$tmp/die.out", 'a']], $pipes, '/',
                ['OFFICE_DATA_DIR' => DATA_DIR, 'OFFICE_RUN_DIR' => TESTS_RUN_DIR, 'PATH' => (string) getenv('PATH'), 'TZ' => 'UTC']);
            $exit = is_resource($p) ? proc_close($p) : -2;
            $heir = (int) @file_get_contents("$tmp/heir.pid");
            $res = readJson(caretakerAutoUpdateResultFile()) ?? [];
            same('auto update job: killed in the middle of the update — no LOCK_UN, what `plugin` started still there', [true, 'running', false],
                [$exit !== 0 && $heir > 0 && posix_kill($heir, 0), $res['result'] ?? null, $res['done'] ?? null], (string) @file_get_contents("$tmp/die.out"));
            same('auto update: … its lock went with it (nothing it started holds it), the page says nothing is running', [false, null],
                [caretakerAutoUpdateLockHeld(caretakerAutoUpdateLock()), caretakerAutoUpdatePublic()['last']]);
            $before = $launched;
            same('auto update: … the next day at the hour the job starts again', ['launched', 1],
                [caretakerAutoUpdateTick($day + 30 * 86400 + 4 * 3600 + 30, ['busy' => fn (): ?string => $busy([], '', false, caretakerAutoUpdateLock())] + $h), $launched - $before]);
        } finally {
            if ($heir > 0) {
                posix_kill($heir, 9);
            }
        }

        // the wiring: his minute, his job, his action, the page
        $src = fn (string $f) => (string) file_get_contents(OFFICE_DIR . "/$f");
        check('auto update: wired — the tick, the at job, the action, the page\'s row', str_contains($src('agent/desks/caretaker.php'), 'caretakerAutoUpdateTick($now);')
            && str_contains($src('agent/desks/caretaker.php'), 'CT_AU_JOB      => fn (array $args) => caretakerAutoUpdateJob()')
            && str_contains($src('agent/desks/caretaker.php'), "'autoupdate_set' => fn (array \$r) => caretakerAutoUpdateSet(\$r)")
            && str_contains($src('public/desks/caretaker/desk.js'), "Office.api.post(`\${ID}.autoupdate_set`"));
        check('auto update: Unraid\'s own command, started outside the agent (atd)', str_contains($src('agent/desks/caretaker-autoupdate.php'), "hostLaunch(CT_AU_JOB, [PHP_BINARY")
            && str_contains($src('agent/desks/caretaker-autoupdate.php'), "run([\$bin, 'update', \$plg], CT_AU_UPDATE_WAIT)"));
    } finally {
        autoUpdateTEnd($t);
    }
}
