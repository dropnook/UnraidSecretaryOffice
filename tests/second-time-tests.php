<?php
declare(strict_types=1);

/*
 * «Remembered once, never done again» (GitHub #28 and its kin, 2.0.3). The rule: **whatever is remembered and then holds
 * something back needs a test «second time»** — the same key, but the world has changed (the file is back, the name was
 * given anew, the clock was set right). Expected: it is done again, or the reason is said.
 *
 * The search goes by names (SECOND_TIME_WORDS): a memory called otherwise it doesn't see, nor a second one of the same name in
 * the same file. A line names its keys, never «everything in this file».
 *
 * SECOND_TIME lists what the code remembers, testSecondTimeAudit fails for a new one without its line (as testRunDirAudit
 * does for the RAM folder). A line: what it holds back ('' = nothing: shown, counted or set by the user), how it ends, and
 * the name of its test — or, in `why`, the reason there is none.
 */

/** The words a remembered thing goes by in the code (an array key that is written, a file's name, the browser's store) */
const SECOND_TIME_WORDS = 'told|tried|tries|said|skip|skipped|asked|acked|acks|noted|muted|declined|dismissed|refused|warned|notified|known|seen|ignored|later|never|last_run|last_passed|last_told|last_sent|fail_ips|ips|once|silenced|floor';

const SECOND_TIME = [
    // Jack Streamer
    'agent/desks/jack-live.php:jack-playing-tried.json' => ['holds' => 'a second fetch in the same playback', 'ends' => 'the title is no longer in the session (valid answer); a failure after 30 min; 6 h without a look', 'test' => 'testSecondTimeJack'],
    'agent/desks/jack-live.php:jack-playing-said.json' => ['holds' => 'the same reason said again in the same playback; a second question for a Plex file', 'ends' => 'with the playback, as above', 'test' => 'testSecondTimeJack'],
    'agent/desks/jack-live.php:jack-playing-seen.json' => ['holds' => '', 'ends' => 'rewritten at every look', 'why' => 'the wait counts from it; missing or paused starts anew (testJackLive)'],
    'agent/desks/jack-live.php:told'                   => ['holds' => '', 'ends' => 'with its entry', 'why' => 'shown on his page: whether the alarm went out'],
    'agent/desks/jack.php:themes-floor.json'           => ['holds' => 'the warning about waiting theme.mp3', 'ends' => 'a run that collected and has none waiting; only kept once sent', 'why' => 'read to its end 2026-12-23 (jackThemesFloorTell()); its cases are in the theme tests'],
    'agent/desks/jack.php:told'                        => ['holds' => 'as themes-floor.json: its content', 'ends' => 'as there', 'why' => 'the time in that file'],
    'agent/desks/jack-live.php:seen|asked'             => ['holds' => 'a second fetch handed on while one waits for its job (`asked`)', 'ends' => 'its job takes it, or JACK_LIVE_ASK_FRESH s (monotonic)', 'why' => '`seen` is the time inside tried and said (testSecondTimeJack)'],
    'agent/desks/jack-structure.php:asked'             => ['holds' => 'a second structure check at once', 'ends' => 'the check ends', 'why' => 'in the agent\'s memory only'],
    // Ms. Snapshotini
    'agent/lib/snapshotplans.php:last_run'             => ['holds' => 'a plan\'s run', 'ends' => 'the next time of its schedule; a time in the future counts as none', 'test' => 'testSecondTimePlans'],
    'agent/desks/snapshot-lanes.php:seen'              => ['holds' => '', 'ends' => 'with its job', 'why' => 'what a running job of hers has looked at'],
    // Mr. Restori
    'agent/desks/restore-drill.php:last_passed'        => ['holds' => 'the advice to run a drill', 'ends' => '60 days; a time in the future counts as never', 'test' => 'testSecondTimeDrill'],
    'agent/desks/restore-drill.php:refused' => ['holds' => 'a second try after the same backup run', 'ends' => 'the next backup run (auto.json, `run`)', 'why' => 'bound to one run\'s name; the drillDue() cases in run.php have «never twice after the same run» and the next one'],
    'agent/desks/restore-nextcloud.php:tries'          => ['holds' => 'more tries at one step', 'ends' => 'with its restore', 'why' => 'counts within one restore'],
    'agent/desks/restore-partner.php:tried'            => ['holds' => 'his own look at a partner\'s copies', 'ends' => 'RSP_LOOK_EVERY, after a silence RSP_RETRY_EVERY; a time in the future counts as never', 'test' => 'testSecondTimePartnerLook'],
    'agent/desks/restore-partner.php:later'            => ['holds' => 'making a stack a second time', 'ends' => 'with its restore\'s journal', 'why' => 'the user\'s click, once per restore'],
    // Mr. Backupsy
    'agent/desks/backup.php:declined.json'             => ['holds' => 'a proposal the user left out', 'ends' => 'another value proposed; «Propose again»; the share, app or VM is gone', 'test' => 'testSecondTimeDeclined'],
    'agent/desks/backup.php:told'                      => ['holds' => 'the one word about what is left open for 30 days', 'ends' => 'with its note: decided, gone, or left open anew', 'test' => 'testSetupLeftOpenQuiet'],
    'agent/desks/backup.php:declined-reset.json'       => ['holds' => '', 'ends' => 'the next reset replaces it', 'why' => 'the declined ones put aside at a reset, read by nothing'],
    'agent/desks/backup.php:declined'                  => ['holds' => '', 'ends' => 'with the answer', 'why' => 'the list above, given to the page'],
    'agent/desks/backup.php:seen'                      => ['holds' => '', 'ends' => 'in memory, a stamp', 'why' => 'waits until a file is calm'],
    'agent/desks/backup.php:skipped.json'              => ['holds' => '', 'ends' => 'the next run that starts', 'why' => 'the engine\'s word about a run that couldn\'t start, shown'],
    'agent/desks/backup-format.php:devs-seen.json'     => ['holds' => 'the word about a USB disk plugged in', 'ends' => 'a disk not on the list yet', 'why' => 'the disk by its own name, not its place; not followed to its end'],
    // the Team Lead
    'agent/desks/caretaker.php:told'                   => ['holds' => 'the notification about a red point', 'ends' => 'the point is solved; not taken by Unraid: tried 3 times', 'test' => 'testSecondTimeTeamLead'],
    'agent/desks/caretaker.php:acked'                  => ['holds' => '', 'ends' => 'with the tour', 'why' => 'the mark of acks.json on a finding'],
    'agent/desks/caretaker.php:seen'                   => ['holds' => 'a point answered «I know, thanks» (acks.json)', 'ends' => 'its content changes, it is solved, or 30 days without it', 'test' => 'testAckContent'],
    'agent/lib/*.php:acks.json'                        => ['holds' => 'as above', 'ends' => 'as above', 'test' => 'testAckContent'],
    'agent/desks/caretaker*.php:acks.json'             => ['holds' => 'as above', 'ends' => 'as above', 'test' => 'testAckContent'],
    'agent/lib/migrate.php:acks'                       => ['holds' => '', 'ends' => 'one step at an update', 'why' => 'carries the notes over'],
    'agent/desks/caretaker-autoupdate.php:tried'       => ['holds' => 'a second automatic update on the same day', 'ends' => 'the next day (the date, compared for equality)', 'why' => 'a clock set back makes it another day: due'],
    'agent/desks/caretaker-autoupdate.php:told' => ['holds' => 'telling one finished update twice', 'ends' => 'the next update writes a new result', 'why' => 'belongs to one result file'],
    'agent/desks/caretaker-autoupdate.php:skipped'     => ['holds' => '', 'ends' => 'the next try', 'why' => 'why today\'s update didn\'t go, shown'],
    'agent/desks/advisor.php:seen'                     => ['holds' => '', 'ends' => 'the next visit', 'why' => 'when his guide was read last'],
    // Fanboy
    'agent/desks/fanboy-control.php:told'              => ['holds' => 'the same alarm told again', 'ends' => 'the alarm is over (fanboyUntell()); not taken by Unraid: the agent tries again, 3 times in all', 'test' => 'testSecondTimeFanboy'],
    'agent/desks/fanboy.php:told.json'                 => ['holds' => 'as above, from the agent\'s side', 'ends' => 'fanboyUntellOnce(); a restart of the server', 'test' => 'testSecondTimeFanboy'],
    'agent/desks/fanboy-control.php:refused'           => ['holds' => '', 'ends' => 'a write that went through', 'why' => 'counts refused writes; the fan goes to the BIOS and it is said (testFanboyR5Refused)'],
    'agent/desks/fanboy-watch.php:seen|told' => ['holds' => 'telling about a watched fan again', 'ends' => 'it turned for 2 minutes', 'test' => 'testFanboyR6WatchLearn'],
    // Dr. Hippocrash
    'agent/desks/hippocrash-exam.php:skipped'          => ['holds' => '', 'ends' => 'with the next examination', 'why' => 'whom the last one left in peace, shown'],
    'agent/desks/hippocrash-file.php:seen'             => ['holds' => '', 'ends' => 'HIPPO_FILE_END without the disk; a time in the future counts as now', 'why' => 'when a disk was last read, shown'],
    'agent/desks/hippocrash-op.php:said'               => ['holds' => '', 'ends' => 'his next job; a start of the array or the server', 'why' => 'how his last job at the operating table ended, shown (testHippoOpSince)'],
    'agent/desks/hippocrash-smart.php:asked'           => ['holds' => '', 'ends' => 'DISKLOOK_FORGET; the next answer', 'why' => 'when a disk was last asked for its self-tests: tells «none yet» from «not looked up yet»'],
    'agent/desks/hippocrash-smart.php:refused'         => ['holds' => '', 'ends' => 'the disk\'s next answer', 'why' => 'shown: the disk didn\'t take the last self-test; the next click asks it anew (testSecondTimeHippo)'],
    // Ms. Logs, Ms. Dustdevil
    'agent/desks/logs-flood.php:told'                  => ['holds' => 'the warning «the log is filling up»', 'ends' => 'back under the threshold; not taken by Unraid: tried 3 times', 'test' => 'testSecondTimeLogs'],
    'agent/desks/logs-flood.php:tries'                 => ['holds' => '', 'ends' => 'with the case', 'why' => 'counts the tries of `told`'],
    'agent/desks/logs.php:skip'                        => ['holds' => '', 'ends' => 'with the answer', 'why' => 'folds a repeated line on the page'],
    'agent/desks/cleanup.php:asked'                    => ['holds' => 'clearing the build cache a second time while one is going on', 'ends' => 'its process ends - also one an earlier agent started: by its pid and start time, never by a clock', 'test' => 'testCleanupBuildCache'],
    'agent/desks/cleanup*.php:noted|seen|skipped'                       => ['holds' => '', 'ends' => 'with its job or look', 'why' => 'what a look found; hidden advice hangs on its content (befund 2026-12-23)'],
    // shared
    'agent/lib/leftovers.php:letgo-tries.json'         => ['holds' => 'more tries at clearing what a let-go left', 'ends' => 'LEFTOVER_LETGO_TRIES or LEFTOVER_LETGO_DAYS; the next click', 'why' => 'not followed to its end'],
    'src/staff.php:letgo-tries.json'                   => ['holds' => '', 'ends' => 'as above', 'why' => 'a new let-go starts it anew'],
    'agent/lib/skipplaces.php:skip-places.json'        => ['holds' => 'Ms. Dustdevil\'s looks at a place', 'ends' => 'the user takes it off the list', 'why' => 'the user\'s word: a share that comes back is left out again on purpose'],
    'agent/lib/snapshotplans.php:skipped'              => ['holds' => '', 'ends' => 'with the look', 'why' => 'the targets asleep in this run'],
    'agent/lib/wheremap.php:floor'                     => ['holds' => '', 'ends' => 'with the look', 'why' => 'a number of the map'],
    'agent/lib/house.php:told'                         => ['holds' => 'a second line about one job lost in atd', 'ends' => 'with the job', 'why' => 'one entry per job'],
    'agent/lib/paritywhy.php:noted|told' => ['holds' => 'telling one finding about a parity check twice', 'ends' => 'the next check', 'why' => 'belongs to one check; not followed to its end'],
    'agent/lib/partner.php:last_run|told' => ['holds' => 'telling again that a partner is silent', 'ends' => 'it is heard; another silence (`since`); a reminder after PARTNER_NOTIFY_AGAIN', 'why' => 'the time of the reminder alone could lie in the future (a clock that was ahead): then only the reminder is late, the first word never'],
    'agent/lib/poollevel.php:asked'                    => ['holds' => '', 'ends' => 'the next question', 'why' => 'when a pool was measured'],
    'agent/lib/report.php:told' => ['holds' => 'the same news about a report told twice', 'ends' => 'another kind of news (first answer, public, done)', 'why' => 'each kind comes once in a report\'s life; a later answer is left out on purpose (the inbox\'s time moves with every label)'],
    'agent/lib/usonet.php:ips'                         => ['holds' => '', 'ends' => 'the next status', 'why' => 'the node\'s addresses, shown'],
    'src/supporter.php:asked|later|never' => ['holds' => 'the question for support', 'ends' => 'asked again after a while, a few times; «never» for good', 'why' => 'the user decides'],
    // the Night Watchman (2.0.3: his memories are worked on in a task of their own)
    'agent/desks/watchman*.php:fail_ips'               => ['holds' => 'entries about failed logins from an address you answered for', 'ends' => 'far more than its usual day (told); 30 quiet days', 'test' => 'testSecondTimeWatchmanFails'],
    'agent/desks/watchman*.php:notified|told'          => ['holds' => 'the same notification again', 'ends' => 'only kept once sent; a time ahead counts as due', 'test' => 'testSecondTimeWatchman'],
    'agent/desks/watchman-disks.php:known'             => ['holds' => 'telling again about a disk or a pool device that is broken', 'ends' => 'he sees it healed, gone or another disk in its place; it gets worse', 'test' => 'testSecondTimeWatchmanDisks'],
    'agent/lib/disklook.php:seen'                      => ['holds' => '', 'ends' => 'with the look', 'why' => 'the devices it found, by name'],
    'agent/lib/disklook.php:disks-seen.json'           => ['holds' => '', 'ends' => 'read once, at his very first look', 'why' => 'the backup engine\'s list of what was ever mounted here; what he remembers of a place himself ends with the place (testSecondTimeWatchmanDisks)'],
    'agent/desks/watchman*.php:tries'                  => ['holds' => '', 'ends' => 'with its entry; dropped once told or after OFFICE_NOTIFY_TRIES', 'why' => 'counts the tries of `told`'],
    'agent/desks/watchman*.php:ips'                    => ['holds' => 'the entry «login from a new address»', 'ends' => 'the cap of the list', 'why' => 'finding 5 of 2026-12-23: whether it ends after quiet days is the owner\'s decision, not made yet'],
    'agent/desks/watchman*.php:acks|asked|cve-tried.json|known|muted|no-acks.json|noted|seen|seen.json' => ['holds' => 'entries about what is known, noted or answered', 'ends' => 'a fingerprint, 30 days without it, or the cap', 'why' => 'read to their ends 2026-12-23 (befund: in order)'],
    'agent/lib/watchnet.php:fail_ips|ips|noted|seen|skipped'                         => ['holds' => 'as his', 'ends' => 'as his', 'why' => 'the reader of the same book'],
    // the browser
    'public/assets/core.js:tip.never'                  => ['holds' => 'the tips', 'ends' => 'the user switches them on again', 'why' => 'the user\'s choice'],
    'public/assets/core.js:update.later'               => ['holds' => 'the hint about a new version', 'ends' => 'the next version', 'why' => 'keyed by the version'],
    'public/desks/backup/desk.js:backup.proposals_dismissed' => ['holds' => 'the bar with new proposals', 'ends' => 'the next plan (its time)', 'why' => 'keyed by the plan'],
    // the backup engine (bash, state/): read for the findings of 2026-12-23
    'backup:kept-local.json|new-local.json|new-healed.json|partner-left.json|partners-kept.ini|parts-held.json|kopia-held.json|kopia-reach.json|kopia-watch.json|meant-empty.json|unheld.json|skipped.json|disks-seen.json|asleep.json'
        => ['holds' => 'what goes offsite or to a partner, and warnings', 'ends' => 'each its own end, mostly by GUID or UUID instead of a name', 'why' => 'the engine\'s own suites; a new folder of an app whose name is known stays local without a word (suspicion, not followed to its end)'],
];

/** Everything remembered in the code by SECOND_TIME_WORDS: «file:key» */
function secondTimeFound(string $dir = OFFICE_DIR): array
{
    $out = [];
    $w = SECOND_TIME_WORDS;
    foreach (array_merge(glob("$dir/agent/*.php") ?: [], glob("$dir/agent/*/*.php") ?: [], glob("$dir/src/*.php") ?: []) as $f) {
        $rel = substr($f, strlen($dir) + 1);
        $src = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], ' ', (string) file_get_contents($f));        // without comments (Unraid's PHP has no tokenizer)
        preg_match_all('/\[[\'"](' . $w . ')[\'"]\](?:\[[^\]\n]*\])*\s*(?:\?\?)?=(?![=>])/', $src, $m);          // written: $x['told'] = …
        preg_match_all('/[\'"\/]((?:[a-z0-9]+-)*(?:' . $w . ')(?:-[a-z0-9]+)*\.json)[\'"]/', $src, $n);            // a file of its own
        preg_match_all('/[\'"](' . $w . ')[\'"]\s*=>\s*[^,\]\n]*(?:\$now|\btime\(\)|\$wall)/', $src, $o);                 // a time kept under it: ['told' => $now]
        foreach (array_unique([...$m[1], ...$n[1], ...$o[1]]) as $k) {
            $out["$rel:$k"] = true;
        }
    }
    foreach (array_merge(["$dir/public/assets/core.js"], glob("$dir/public/desks/*/*.js") ?: []) as $f) {
        preg_match_all('/Office\.store\(\'((?:[a-z_]+\.)*[a-z_]*(?:' . $w . ')[a-z_]*)\'/', (string) file_get_contents($f), $m);
        foreach (array_unique($m[1]) as $k) {
            $out[substr($f, strlen($dir) + 1) . ":$k"] = true;
        }
    }
    foreach (["$dir/backup/backup.sh", "$dir/backup/setup.sh", ...(glob("$dir/backup/lib/*.sh") ?: [])] as $f) {
        preg_match_all('/\$\{?UB_STATE\}?"?\/((?:[a-z0-9]+-)*(?:' . $w . '|kept|held|left|meant|unheld|local|healed|asleep|reach|watch|empty)(?:-[a-z0-9]+)*\.(?:json|ini|txt))/', (string) file_get_contents($f), $m);
        foreach (array_unique($m[1]) as $k) {
            $out["backup:$k"] = true;
        }
    }
    ksort($out);
    return array_keys($out);
}

/** The line of SECOND_TIME that covers a found one, or null */
function secondTimeLine(string $found, array $table = SECOND_TIME): ?string
{
    [$file, $key] = explode(':', $found, 2);
    foreach (array_keys($table) as $line) {
        [$f, $keys] = explode(':', $line, 2);
        foreach (explode('|', $keys) as $k) {
            if (fnmatch($f, $file) && fnmatch($k, $key)) {
                return $line;
            }
        }
    }
    return null;
}

/** Whatever the code remembers has its line — and the line a test «second time», or the reason why not */
function testSecondTimeAudit(): void
{
    $found = secondTimeFound();
    check('second time: the search finds what it is for', count(array_intersect($found, ['agent/desks/jack-live.php:jack-playing-tried.json', 'agent/lib/snapshotplans.php:last_run',
        'agent/desks/caretaker.php:told', 'agent/desks/backup.php:declined.json', 'public/assets/core.js:update.later', 'backup:kept-local.json'])) === 6, implode("\n", $found));
    same('second time: everything remembered has its line in SECOND_TIME (what it holds back, how it ends, its test «second time»)', [],
        array_values(array_filter($found, fn (string $f): bool => secondTimeLine($f) === null)));
    same('second time: … a new one without a line is found', null, secondTimeLine('agent/desks/logs.php:told'));
    $bad = $stale = [];
    foreach (SECOND_TIME as $line => $r) {
        if (trim($r['ends']) === '' || (isset($r['test']) ? !function_exists($r['test']) : trim($r['why'] ?? '') === '')) {
            $bad[] = $line;
        }
        if (!array_filter($found, fn (string $f): bool => secondTimeLine($f, [$line => $r]) !== null)) {
            $stale[] = $line;
        }
    }
    same('second time: each line says how it ends and names a test that exists, or why there is none', [], $bad);
    same('second time: no line for what is no longer there', [], $stale);
}

/** GitHub #28: a film fetched once is fetched again in a later playback — the playback counts, not the session's number */
function testSecondTimeJack(): void
{
    $t = hardeningTmp('second-jack');
    exec('rm -rf ' . escapeshellarg($t) . '/*');
    foreach (['pool/Filme/A', 'user0', 'user', 'data', 'ram', 'disk2/Filme/A', 'disk2/Filme/B'] as $d) {
        @mkdir("$t/$d", 0777, true);
    }
    file_put_contents("$t/disk2/Filme/A/a.mkv", str_repeat('x', 3000));
    file_put_contents("$t/disk2/Filme/B/b.mkv", str_repeat('x', 4000));
    file_put_contents("$t/data/mediacache_exclude.txt", '');
    $settings = ['cache_path' => "$t/pool", 'array_path' => "$t/user0", 'user_path' => "$t/user", 'array_disks_glob' => "$t/disk[0-9]*", 'cache_budget' => '100G',
        'min_free_percent' => 10, 'valid_users' => ['u1', '4711'], 'live' => true, 'live_wait' => 2, 'shares_cfg_dir' => "$t/none",
        'instances' => [['servername' => 'Jellyfin', 'type' => 'jellyfin', 'url' => 'http://jf', 'api_key' => 'k1', 'path_mappings' => ['/m' => "$t/user"]],
                        ['servername' => 'Plex', 'type' => 'plex', 'url' => 'http://plex', 'api_key' => 'k2', 'path_mappings' => ['/data' => "$t/user"]]]];
    file_put_contents("$t/data/mediacache_settings.json", json_encode($settings, JSON_UNESCAPED_SLASHES));
    $launched = 0;
    $now = 10000;
    $jf = fn (bool $paused = false): array => [['Id' => 'dev1', 'UserId' => 'u1', 'UserName' => 'Anna', 'Client' => 'Web', 'DeviceName' => 'TV', 'PlayState' => ['IsPaused' => $paused, 'PlayMethod' => 'DirectPlay'],
        'NowPlayingItem' => ['Id' => 'i1', 'Name' => 'A', 'Path' => '/m/Filme/A/a.mkv', 'Type' => 'Movie']]];
    $idle = [['Id' => 'dev1', 'UserId' => 'u1', 'UserName' => 'Anna', 'Client' => 'Web', 'DeviceName' => 'TV', 'PlayState' => ['IsPaused' => false]]];
    $empty = ['MediaContainer' => ['size' => 0]];
    // one look a minute later; $a: Jellyfin's answer (null: none), $p: Plex's, $more: further answers
    $look = function (mixed $a, mixed $p = null, array $more = [], array $free = [1000000, 500000], int $step = 60) use ($t, &$launched, &$now, $empty): int {
        $now += $step;
        @unlink("$t/ram/" . JACK_LIVE_ASK);
        $before = $launched;
        $answers = array_merge($a === null ? [] : [['http://jf/Sessions', 'k1', $a]], [['http://plex/status/sessions', 'k2', $p ?? $empty]], $more);
        jackLiveLookJob(['dir' => "$t/data", 'run_dir' => "$t/ram", 'host' => jackPlanTestTape("$t/tape.jsonl", $answers, ["$t/pool" => $free]), 'busy' => fn (): bool => false,
            'env' => ['MEDIACACHE_DIR' => "$t/data"], 'now' => $now, 'time' => 1800000000 + $now, 'disk' => fn (string $rel): string => 'disk2',
            'launch' => function () use (&$launched): void { $launched++; }]);
        return $launched - $before;
    };
    $job = function (?string $fails = null) use ($t, &$now): void {
        jackLiveJob(['dir' => "$t/data", 'run_dir' => "$t/ram", 'now' => $now + 5, 'time' => 1800000005 + $now, 'lock' => fn (): bool => true, 'held' => fn (): ?string => null,
            'alive' => fn (int $pid): bool => false, 'refuse' => fn (?array $s): ?string => null, 'start' => fn (): array => [],
            'fetch' => fn (array $a): array => $fails === null ? [0, ['live' => ['done' => true]]] : [1, ['live' => ['done' => false, 'why' => $fails]]],
            'switch' => fn (array $a): array => ['result' => 'off', 'plays' => 'array'], 'sleep' => fn (): array => ['result' => 'off']]);
    };
    $over = fn (): int => $look($idle) + $look($idle);          // the playback is over: gone from the session at two looks in a row
    $entries = fn (?string $why = null): array => array_values(array_filter(jackLiveEntries("$t/data"), fn (array $e): bool => $why === null || ($e['why'] ?? null) === $why));
    $onPool = fn (bool $there) => $there ? file_put_contents("$t/pool/Filme/A/a.mkv", str_repeat('x', 3000)) : @unlink("$t/pool/Filme/A/a.mkv");

    $n = $look($jf()) + $look($jf()) + $look($jf());
    same('second time, film: the first playback — handed on once after the wait', 1, $n);
    $job();
    $onPool(true);
    same('second time, film: fetched — the same playback goes on, nothing fetched again, nothing said', [0, 1], [$look($jf()) + $look($jf(true)) + $look($jf()), count($entries())]);
    // the same evening the file leaves the pool while it still plays: no back and forth in one playback — said once
    $onPool(false);
    $n = 0;
    for ($i = 0; $i < 5; $i++) {
        $n += $look($jf());
    }
    same('second time, film: gone from the pool in the same playback — not fetched again, «tried» said once, not once a minute', [0, 1], [$n, count($entries('tried'))]);
    $n = 0;
    foreach ([null, null, ['nonsense' => 1], null] as $a) {
        $n += $look($a);                                   // the server silent, or an answer that is none
    }
    for ($i = 0; $i < 4; $i++) {
        $n += $look($jf($i === 1));
    }
    same('second time, film: a server that didn\'t answer forgets nothing, nor does a pause — still the same playback', [0, 1], [$n, count($entries('tried'))]);
    // the server just started: one valid answer without anybody, then everyone is back (review K1)
    $n = $look([]);
    for ($i = 0; $i < 4; $i++) {
        $n += $look($jf());
    }
    same('second time, film: one empty answer (a server that just started) is no end of the playback', [0, 1], [$n, count($entries('tried'))]);
    // the playback ends (the session stays: Jellyfin gives a device the same number every time); days later the same film again
    $over();
    $n = $look($jf()) + $look($jf());
    same('second time, film: the same film, device and session number in a new playback — waits, as the first time', 0, $n);
    same('second time, film: … and is fetched again (issue 28)', 1, $look($jf()));
    $job();
    $onPool(true);
    $over();
    $n = $look($jf()) + $look($jf()) + $look($jf()) + $look($jf());
    same('second time, film: still on the pool in the next playback — nothing to fetch, said once', [0, 1], [$n, count($entries('on_pool'))]);
    $onPool(false);
    $over();

    // a failed attempt runs out, also in the same playback
    $look($jf());
    $look($jf());
    $n = $look($jf());
    $job('copy');
    $quiet = 0;
    for ($i = 0; $i < 29; $i++) {
        $quiet += $look($jf());
    }
    same('second time, film: an attempt that failed — not again for half an hour, then once more', [1, 0, 1], [$n, $quiet, $look($jf()) + $look($jf())]);
    $job('copy');
    $e = $entries('copy');
    same('second time, film: … the same failure again: one entry, counted, with both times', [1, 2, true], [count($e), $e[0]['times'] ?? null, ($e[0]['first'] ?? 0) > 0 && $e[0]['first'] < $e[0]['time']]);
    $over();

    // the budget's «not fetched» in two playbacks: one entry, counted — never still, never a minute's entry
    $room = [1000000, 100];
    for ($i = 0; $i < 6; $i++) {
        $look($jf(), null, [], $room);
    }
    $one = $entries('room');
    $over();
    for ($i = 0; $i < 6; $i++) {
        $look($jf(), null, [], $room);
    }
    $two = $entries('room');
    same('second time, reason: no room on Monday, no room on Thursday — one entry, twice, the last time', [1, null, 1, 2, true],
        [count($one), $one[0]['times'] ?? null, count($two), $two[0]['times'] ?? null, ($two[0]['time'] ?? 0) > ($one[0]['time'] ?? 0) && ($two[0]['first'] ?? null) === ($one[0]['time'] ?? 0)]);
    $over();

    // he didn't look for hours (switched off, the array stopped): what he remembers is of another playback
    $look($jf());
    $look($jf());
    $n = $look($jf());
    $job();
    $n2 = $look($jf(), null, [], [1000000, 500000], 7 * 3600) + $look($jf()) + $look($jf()) + $look($jf());
    same('second time, film: seven hours without a look — not taken for the same playback', [1, true], [$n, $n2 >= 1]);
    // an agent before 2.0.3 left its note (a number): it runs out
    $over();
    $look($jf());
    file_put_contents("$t/ram/" . JACK_LIVE_TRIED, json_encode(['0|dev1|i1' => $now]));
    $n = $look($jf()) + $look($jf());
    $n2 = $look($jf(), null, [], [1000000, 500000], 1800);
    same('second time, film: an older agent\'s note (the RAM folder outlives an update) — holds half an hour at most', [0, 1], [$n, $n2]);
    $over();

    // Plex converting names no file (measured 2026-12-23: also with video and audio «copy»): asked from the title, once per playback
    $plex = fn (array $m = []): array => ['MediaContainer' => ['size' => 1, 'Metadata' => [$m + ['ratingKey' => '17', 'key' => '/library/metadata/17', 'type' => 'movie', 'title' => 'B', 'Session' => ['id' => 'ps1'],
        'User' => ['id' => '4711', 'title' => 'anna'], 'Player' => ['product' => 'Plex Web', 'title' => 'Chrome', 'state' => 'playing'],
        'TranscodeSession' => ['key' => '/transcode/sessions/ps1', 'videoDecision' => 'copy', 'audioDecision' => 'copy', 'protocol' => 'hls', 'container' => 'mpegts'],
        'Media' => [['id' => '41', 'container' => 'mpegts', 'protocol' => 'hls', 'selected' => true, 'Part' => [['id' => '52', 'container' => 'mpegts', 'protocol' => 'hls', 'decision' => 'transcode', 'selected' => true]]]]]]]];
    $title = [['http://plex/library/metadata/17', 'k2', ['MediaContainer' => ['size' => 1, 'Metadata' => [['ratingKey' => '17', 'type' => 'movie', 'Media' => [
        ['id' => 40, 'Part' => [['id' => 51, 'file' => '/data/Filme/B/b (4K).mkv']]], ['id' => 41, 'Part' => [['id' => 52, 'file' => '/data/Filme/B/b.mkv', 'size' => 4000]]]]]]]]]];
    $n = $look([], $plex(), $title) + $look([], $plex()) + $look([], $plex());          // the tape answers for the title only at the first look
    $ask = readJson("$t/ram/" . JACK_LIVE_ASK);
    same('second time, Plex converting: the file from the title — the version played, not the first one; asked once', [1, 'Filme/B/b.mkv', '/data/Filme/B/b.mkv', 'transcode'],
        [$n, $ask['rel'] ?? null, $ask['session']['path'] ?? null, $ask['session']['method'] ?? null]);
    $look([]);
    $look([]);
    $before = count($entries());
    $n = $look([], $plex(['Media' => [['id' => '99', 'selected' => true, 'Part' => [['id' => '98', 'decision' => 'transcode', 'selected' => true]]]]]), $title);
    for ($i = 0; $i < 5; $i++) {
        $n += $look([], $plex(['Media' => [['id' => '99', 'selected' => true, 'Part' => [['id' => '98', 'decision' => 'transcode', 'selected' => true]]]]]));
    }
    same('second time, Plex converting: a version the title doesn\'t name — never a guess; said once, with why', [0, 1, $before + 1], [$n, count($entries('no_path')), count($entries())]);
    $look([]);
    $look([]);
    $n = 0;
    for ($i = 0; $i < 6; $i++) {
        $n += $look([], $plex());                          // the title never answered
    }
    same('second time, Plex converting: the title not answered — asked again at three looks, then said (counted)', [0, 1, 2], [$n, count($entries('no_path')), $entries('no_path')[0]['times'] ?? null]);
    $look([]);
    $look([]);
    $before = count($entries());
    $live = $plex(['live' => '1', 'key' => '/livetv/sessions/x', 'ratingKey' => '99']);
    $bare = ['MediaContainer' => ['size' => 1, 'Metadata' => [['ratingKey' => '20', 'type' => 'movie', 'title' => 'no file', 'Session' => ['id' => 'ps3'], 'Player' => ['state' => 'playing']]]]];
    $n = 0;
    foreach ([$live, $live, $live, $live, $bare, $bare, $bare, $bare] as $p) {
        $n += $look($idle, $p);
    }
    same('second time, Plex: live TV and a session that plays nothing — no candidate, not a word', [0, $before], [$n, count($entries())]);
    // Plex may give every playback a number of its own: the same reason is still one entry, counted (review K3)
    foreach (['px1', 'px2'] as $id) {
        for ($i = 0; $i < 4; $i++) {
            $look([], $plex(['Session' => ['id' => $id], 'ratingKey' => '30', 'key' => '/library/metadata/30', 'title' => 'C',
                'Media' => [['id' => '1', 'Part' => [['id' => '1', 'file' => '/data/Filme/B/b.mkv']]]], 'TranscodeSession' => null]), [], [1000000, 100]);
        }
        $look([]);
        $look([]);
    }
    $c = array_values(array_filter($entries('room'), fn (array $e): bool => $e['title'] === 'C'));
    same('second time, reason: another session number for each playback — one entry, twice', [1, 2], [count($c), $c[0]['times'] ?? null]);
    exec('rm -rf ' . escapeshellarg($t) . '/*');
}

/** A plan that ran while the server's clock was ahead: due once the clock is right, and what it takes then stays */
function testSecondTimePlans(): void
{
    $tmp = hardeningTmp('second-plans');
    $keep = [$GLOBALS['snapPlanFile'] ?? null, $GLOBALS['snapPlanStateFile'] ?? null];
    $GLOBALS['snapPlanStateFile'] = "$tmp/state.json";
    $plan = ['id' => 'hourly', 'label' => 'Hourly', 'enabled' => true, 'cron' => '0 * * * *', 'targets' => ['zfs:tank/a'], 'keep' => 2, 'max_days' => 0, 'recursive' => false];
    $GLOBALS['snapPlanFile'] = "$tmp/plans.json";
    file_put_contents("$tmp/plans.json", json_encode(['plans' => [$plan]]));
    $now = (int) mktime(12, 5, 0, 12, 23, 2026);
    $ran = [];
    $run = function (array $p, int $at) use (&$ran, $tmp): array {
        $ran[] = $p['id'];
        file_put_contents("$tmp/state.json", json_encode([$p['id'] => ['last_run' => $at]]));
        return [];
    };
    try {
        same('second time, plan: the test\'s plan is read', ['hourly'], array_column(snapPlans(), 'id'));
        file_put_contents("$tmp/state.json", json_encode(['hourly' => ['last_run' => $now + 400 * 86400]]));
        snapPlansRunDue(true, $now, $run);
        snapPlansRunDue(true, $now + 300, $run);
        same('second time, plan: last run a year ahead (the clock was wrong) — it runs now, once', ['hourly'], $ran);
        $ran = [];
        file_put_contents("$tmp/state.json", json_encode(['hourly' => ['last_run' => $now + 60]]));
        snapPlansRunDue(true, $now, $run);
        same('second time, plan: a minute ahead (a small step of the clock) — not twice for that', [], $ran);
        // the clock an hour ahead (a hardware clock on local time): the daily run of 02:00 went at 01:00 — not again at 01:05, nor at 02:00
        $daily = ['id' => 'daily', 'cron' => '0 2 * * *'] + $plan;
        file_put_contents("$tmp/plans.json", json_encode(['plans' => [$daily]]));
        $at = fn (int $h, int $m, int $day = 23): int => (int) mktime($h, $m, 5, 12, $day, 2026);
        $ran = [];
        file_put_contents("$tmp/state.json", json_encode(['daily' => ['last_run' => $at(2, 0)]]));
        foreach ([$at(1, 5), $at(1, 30), $at(2, 0), $at(2, 5)] as $t) {
            snapPlansRunDue(true, $t, $run);
        }
        $n = count($ran);
        snapPlansRunDue(true, $at(2, 0, 24), $run);
        same('second time, plan: an hour ahead, daily — no second run that day, the next day as ever', [0, ['daily']], [$n, $ran]);
        // three hours ahead, every hour: runs would be missed until then — due
        file_put_contents("$tmp/plans.json", json_encode(['plans' => [$plan]]));
        $ran = [];
        file_put_contents("$tmp/state.json", json_encode(['hourly' => ['last_run' => $at(15, 0)]]));
        snapPlansRunDue(true, $at(12, 5), $run);
        snapPlansRunDue(true, $at(12, 10), $run);
        snapPlansRunDue(true, $at(13, 0), $run);
        same('second time, plan: three hours ahead, hourly — due now, then every hour', ['hourly', 'hourly'], $ran);
        // … and at 15:00 its name is there from before: that place has its one, no «plan failed»
        $asked = [];
        $r = snapPlanRun(['targets' => ['zfs:tank/a', 'zfs:tank/b']] + $plan, $at(15, 0), ['asleep' => fn (): array => [],
            'scan' => fn (array $b = []): array => ['zfs' => ['pools' => [['name' => 'tank']], 'volumes' => [['id' => 'zfs:tank/a', 'pool' => 'tank'], ['id' => 'zfs:tank/b', 'pool' => 'tank']],
                'snapshots' => [['id' => 'zfs:tank/a@' . snapPlanName('hourly', $at(15, 0)), 'fs' => 'zfs', 'ds' => 'tank/a', 'vol' => 'zfs:tank/a', 'name' => snapPlanName('hourly', $at(15, 0)), 't' => 1]]]],
            'create' => function (array $q) use (&$asked): array { $asked[] = $q['targets']; return ['created' => $q['targets'], 'failures' => []]; },
            'delete' => fn (array $ids): array => ['deleted' => [], 'failures' => []]]);
        same('second time, plan: this minute\'s name there from the time the clock was ahead — only the other place is taken, no failure', [[['zfs:tank/b']], 'ok', 1], [$asked, $r['result'] ?? null, $r['created'] ?? null]);
        // the clock years BEHIND (an empty battery): a true birth lies in its future and stays as it is (N3)
        $born = $at(12, 0) - 86400;
        file_put_contents("$tmp/plans.json", json_encode(['plans' => [['born' => $born] + $plan]]));
        snapPlansRunDue(true, (int) mktime(12, 5, 0, 1, 1, 2020), $run);
        same('second time, plan: the clock in 2020 — a plan\'s true birth isn\'t put back', $born, snapPlans()[0]['born'] ?? null);
        // made while the clock was ahead: «born» in the future — its snapshots count as its own again
        file_put_contents("$tmp/plans.json", json_encode(['plans' => [['born' => $at(12, 0) + 400 * 86400] + $plan]]));
        file_put_contents("$tmp/state.json", json_encode(['hourly' => ['last_run' => $at(12, 0) + 400 * 86400]]));
        snapPlansRunDue(true, $at(12, 5), $run);
        $p = snapPlans()[0];
        same('second time, plan: born in the future — its birth put to now: what it takes is its own, what another plan of the name left long ago isn\'t', [$at(12, 5), true, false],
            [$p['born'] ?? null, snapPlanOwns($p, snapPlanName('hourly', $at(13, 0))), snapPlanOwns($p, snapPlanName('hourly', $at(12, 0) - 30 * 86400))]);
    } finally {
        [$GLOBALS['snapPlanFile'], $GLOBALS['snapPlanStateFile']] = $keep;
    }
    $snap = fn (int $t): array => ['id' => 'zfs:tank/a@' . snapPlanName('hourly', $t), 'fs' => 'zfs', 'ds' => 'tank/a', 'vol' => 'zfs:tank/a', 'name' => snapPlanName('hourly', $t), 't' => $t];
    $ahead = [$snap($now + 400 * 86400), $snap($now + 400 * 86400 + 3600), $snap($now + 400 * 86400 + 7200)];
    $doomed = snapPlanDoomed($plan, ['zfs:tank/a'], [...$ahead, $snap($now), $snap($now - 3600), $snap($now - 7200)], $now, ['uso-backup-']);
    same('second time, plan: snapshots named in the future take no place — the one just taken and the one before stay (keep 2), the third goes', ['zfs:tank/a@' . snapPlanName('hourly', $now - 7200)], $doomed);
    // `max_days` and a clock that is ahead now: the series is not «too old» all at once (review M4)
    $aged = ['keep' => 24, 'max_days' => 30] + $plan;
    $series = array_map(fn (int $i): array => $snap($now - $i * 3600), range(0, 9));
    $far = $now + 2 * 365 * 86400;
    same('second time, max_days: the clock two years ahead — nothing of the series goes by its age, at the first run nor at the next', [[], []],
        [snapPlanDoomed($aged, ['zfs:tank/a'], [$snap($far), ...$series], $far, ['uso-backup-']),
         snapPlanDoomed($aged, ['zfs:tank/a'], [$snap($far + 3600), $snap($far), ...$series], $far + 3600, ['uso-backup-'])]);
    $near = $now + 29 * 86400 + 80000;
    same('second time, max_days: ahead by a little less than max_days — neither', [], snapPlanDoomed($aged, ['zfs:tank/a'], [$snap($near), ...$series], $near, ['uso-backup-']));
    $short = ['max_days' => 1] + $aged;
    $day = array_map(fn (int $i): array => $snap($now - $i * 3600), range(0, 23));
    same('second time, max_days: one day kept, the clock two years ahead — the newer half stays', [true, 'zfs:tank/a@' . snapPlanName('hourly', $now - 23 * 3600)],
        [count($d = snapPlanDoomed($short, ['zfs:tank/a'], [$snap($far), ...$day], $far, ['uso-backup-'])) < 13, end($d)]);
    // only the longest gap is cut: a disk awake once a week, three snapshots each time (N2)
    $weekly = array_merge(...array_map(fn (int $w): array => array_map(fn (int $h): array => $snap($now - $w * 7 * 86400 - $h * 3600), range(0, 2)), range(0, 11)));
    $left = array_diff(array_column($weekly, 'id'), snapPlanDoomed(['keep' => 1000] + $aged, ['zfs:tank/a'], $weekly, $now, ['uso-backup-']));
    same('second time, max_days: an hourly plan on a disk awake once a week — 30 days stay about 30 days (one gap cut), not months', 18, count($left));
    // a monthly plan with only one time in the next 40 days: the jump is cut too (N4)
    $first = fn (int $back): int => (int) mktime(3, 0, 0, 12 - $back, 1, 2026);
    $months = array_map(fn (int $i): array => $snap($first($i)), range(0, 5));
    $ahead2 = (int) mktime(3, 0, 5, 12, 2, 2028);
    same('second time, max_days: a monthly plan, the clock two years ahead — the newest of the series stay', [],
        array_intersect(array_column(array_slice($months, 0, 2), 'id'), snapPlanDoomed(['cron' => '0 3 1 * *', 'keep' => 12, 'max_days' => 90] + $plan, ['zfs:tank/a'], [$snap($ahead2), ...$months], $ahead2, ['uso-backup-'])));
    $plain = array_map(fn (int $i): array => $snap($now - $i * 86400), range(0, 40));
    same('second time, max_days: a clock that is right — older than 30 days goes, as before', 10, count(snapPlanDoomed(['cron' => '0 12 * * *', 'keep' => 99, 'max_days' => 30] + $plan, ['zfs:tank/a'], $plain, $now, ['uso-backup-'])));
    same('second time, plan: … nothing of the future ones deleted either', [], snapPlanDoomed($plan, ['zfs:tank/a'], [...$ahead, $snap($now)], $now, ['uso-backup-']));
}

/** The restore drill after a clock that was ahead: comes again, and nobody says «in order» by a date in the future */
function testSecondTimeDrill(): void
{
    $night = strtotime('2026-11-03 02:40');
    $run = ['mode' => 'backup', 'result' => 'ok', 'finished' => $night - 600, 'run' => '20261103-0200'];
    $old = $night - 90 * 86400;
    $ahead = ['last' => ['started' => $night + 300 * 86400, 'result' => 'passed'], 'last_passed' => $night + 300 * 86400];
    same('second time, drill: the last one 300 days ahead — monthly and weekly it is due again', ['monthly', 'weekly'],
        [drillDue(['schedule' => 'monthly', 'weekday' => 2], $run, $ahead, null, $old, $night), drillDue(['schedule' => 'weekly', 'weekday' => 2], $run, $ahead, null, $old, $night)]);
    $f = drillChecks($ahead, $old, $night)[0] ?? [];
    same('second time, drill: … and the Team Lead doesn\'t say «in order» by it', ['drill', false, 1], [$f['id'] ?? null, $f['ok'] ?? null, $f['params']['never'] ?? null]);
    $f = drillChecks(['last_passed' => $night - 5 * 86400] + $ahead, $old, $night)[0] ?? [];
    same('second time, drill: passed five days ago — in order, as before', [true, 5], [$f['ok'] ?? null, $f['params']['days'] ?? null]);
    require_once OFFICE_DIR . '/src/dashboard.php';
    $d = officeDashDrill(['interface' => 1] + $ahead, $night);
    same('second time, drill: no green tick on the Dashboard either', 'restore.dash_drill_overdue', $d[0] ?? null);
}

/** The Team Lead: «red since» from a clock that was ahead, and a notification Unraid didn't take */
function testSecondTimeTeamLead(): void
{
    $t0 = 1_800_000_000;
    $one = ['backup:schedule:' => ['desk' => 'backup', 'id' => 'schedule', 'params' => []]];
    [$tr, $tell] = caretakerNotifyStep(['backup:schedule:' => ['since' => $t0 + 86400 * 90, 'told' => null] + $one['backup:schedule:']], $one, $t0, true, 1800);
    same('second time, red point: since a time in the future — told now, its time put right', [['schedule'], $t0], [array_column($tell, 'id'), $tr['backup:schedule:']['since']]);
    $tmp = hardeningTmp('second-lead');
    file_put_contents("$tmp/notify", "#!/bin/bash\necho call >>" . escapeshellarg("$tmp/calls") . "\nexit \$(cat " . escapeshellarg("$tmp/exit") . ")\n");
    chmod("$tmp/notify", 0755);
    $env = [getenv('OFFICE_NOTIFY_BIN'), getenv('OFFICE_NOTIFY_STAMP')];
    putenv("OFFICE_NOTIFY_BIN=$tmp/notify");
    putenv("OFFICE_NOTIFY_STAMP=$tmp/second");
    @mkdir("$tmp/centre", 0700, true);              // the notification centre with its guard, as on a server
    putenv("OFFICE_NOTIFY_HOME=$tmp/centre");
    $checks = ['backup' => [finding('schedule', 'required', false)]];
    $calls = fn (): int => count(@file("$tmp/calls") ?: []);
    $at = function (int $s) use ($checks, $tmp, $t0, $calls): array {
        $d = caretakerNotifyEvaluate($checks, "$tmp/n.json", $t0 + $s, 'en');
        return [$calls(), ($d['red']['backup:schedule:']['told'] ?? null) !== null, $d['last']['sent'] ?? null];
    };
    try {
        file_put_contents("$tmp/exit", '1');
        same('second time, notification: Unraid\'s script fails — not told, tried again at the next tour', [[0, false, null], [1, false, false], [2, false, false]], [$at(0), $at(1800), $at(3600)]);
        file_put_contents("$tmp/exit", '0');
        same('second time, notification: … it works again: told, and then quiet', [[3, true, true], [3, true, true]], [$at(5400), $at(7200)]);
        foreach (["$tmp/n.json", "$tmp/calls", "$tmp/centre/notify-guard"] as $f) {
            @unlink($f);
        }
        file_put_contents("$tmp/exit", '1');
        $got = [$at(0), $at(1800), $at(3600), $at(5400), $at(7200), $at(9000)];
        same('second time, notification: never works — three tries, then it rests', [0, 1, 2, 3, 3, 3], array_column($got, 0));
        // it hangs or fails after Unraid has the file: told — never twice
        foreach (["$tmp/n.json", "$tmp/calls", "$tmp/centre/notify-guard"] as $f) {
            @unlink($f);
        }
        @mkdir("$tmp/unraid/unread", 0700, true);
        file_put_contents("$tmp/notify", "#!/bin/bash\necho call >>" . escapeshellarg("$tmp/calls") . "\nprintf 'subject=\"%s\"\\n' \"\$4\" >" . escapeshellarg("$tmp/unraid/unread") . "/Unraid_Secretary_Office_\$(date +%s).notify\nexit 1\n");
        putenv("OFFICE_NOTIFY_DIR=$tmp/unraid");
        same('second time, notification: the script fails, but Unraid has it — told, not once more', [[0, false, null], [1, true, true], [1, true, true]], [$at(0), $at(1800), $at(3600)]);
        putenv('OFFICE_NOTIFY_DIR');
    } finally {
        putenv('OFFICE_NOTIFY_DIR');
        putenv('OFFICE_NOTIFY_HOME');
        putenv($env[0] === false ? 'OFFICE_NOTIFY_BIN' : "OFFICE_NOTIFY_BIN=$env[0]");
        putenv($env[1] === false ? 'OFFICE_NOTIFY_STAMP' : "OFFICE_NOTIFY_STAMP=$env[1]");
    }
}

/** Fanboy: an alarm Unraid didn't take is told by the agent — never by the control's own loop again */
function testSecondTimeFanboy(): void
{
    $t = fanboyT('second');
    try {
        file_put_contents("{$t['tmp']}/notify", "#!/bin/bash\nprintf '%s\\n' \"\$*\" >>" . escapeshellarg("{$t['tmp']}/notify.log") . "\nexit \$(cat " . escapeshellarg("{$t['tmp']}/exit") . ")\n");
        $calls = fn (): int => count(@file("{$t['tmp']}/notify.log") ?: []);
        $exit = fn (int $n) => file_put_contents("{$t['tmp']}/exit", (string) $n);
        @mkdir("{$t['tmp']}/centre", 0700, true);
        putenv("OFFICE_NOTIFY_HOME={$t['tmp']}/centre");
        $c = ['told' => []];
        $tell = function () use (&$c): void { fanboyTell($c, 'alarm:stands:Front', 'alarm_stands', ['fan' => 'Front', 'zone' => 'Case', 'min' => 5], 'alert'); };
        $exit(1);
        $tell();
        $tell();
        $n = [$calls()];
        $m = fanboyMono();
        fanboyTellAgain($m + 10);
        $n[] = $calls();
        fanboyTellAgain($m + 70);
        $n[] = $calls();
        $exit(0);
        fanboyTellAgain($m + 140);
        fanboyTellAgain($m + 999);
        $n[] = $calls();
        same('second time, fan alarm: the control tries once; the agent again a minute later until it went, then quiet', [1, 1, 2, 3], $n);
        $exit(1);
        fanboyUntell($c, 'alarm:');
        fanboyTell($c, 'alarm:stands:Rear', 'alarm_stands', ['fan' => 'Rear', 'zone' => 'Case', 'min' => 5], 'alert');
        fanboyUntell($c, 'alarm:');
        fanboyTellAgain($m + 5000);
        same('second time, fan alarm: over before Unraid took it — not told afterwards', 4, $calls());
        fanboyTellOnce('crashed', 'crashed', ['pause' => 30, 'max' => 3, 'window' => 30], 'warning');
        $m = fanboyMono();
        for ($i = 1; $i <= 6; $i++) {
            fanboyTellAgain($m + $i * 100);
        }
        same('second time, fan notice from the agent: never taken — three tries in all, then given up', [7, []], [$calls(), glob(fanboyRunDir() . '/again/*.json') ?: []]);
        fanboyTellOnce('holds', 'holds', [], 'warning');
        $exit(0);
        fanboyTellAgain(fanboyMono() + 70);
        same('second time, fan warning: failed once — a minute later it goes (the guard\'s 20 hours count only what went)', [9, []], [$calls(), glob(fanboyRunDir() . '/again/*.json') ?: []]);
    } finally {
        putenv('OFFICE_NOTIFY_HOME');
        fanboyTEnd();
    }
}

/** A «Leave out» ends with the share, app or VM it was said of — and with nothing that only sleeps or is switched off */
function testSecondTimeDeclined(): void
{
    $tmp = hardeningTmp('second-declined');
    @mkdir("$tmp/shares", 0700, true);
    $keep = $GLOBALS['backupDeclineDir'] ?? null;
    $GLOBALS['backupDeclineDir'] = "$tmp/decl";
    $all = ['share|Filme|mode' => 'off', 'share|media|mode' => 'kopia', 'app|web|kopia' => 'yes', 'app|gone|kopia' => 'yes', 'app|my_stack|kopia' => 'yes', 'dump|stack-db|type' => 'postgres',
            'vm|win|mode' => 'snapshot', 'vm|old|mode' => 'snapshot', 'general|keep_logs' => '30'];
    $fill = function () use ($all): void {
        @unlink(backupDeclineFile());
        foreach ($all as $k => $v) {
            backupDecline($k, $v);
        }
    };
    $ini = fn (array $names) => file_put_contents("$tmp/shares.ini", implode('', array_map(fn ($n) => "[\"$n\"]\nname=\"$n\"\n", $names)));
    file_put_contents("$tmp/compose.yaml", "services:\n  db:\n    container_name: stack-db\n");
    $array = true;
    $h = ['shares_ini' => "$tmp/shares.ini", 'shares_dir' => "$tmp/shares", 'array' => function () use (&$array): bool { return $array; },
          'stacks' => fn (): array => [['name' => 'My Stack', 'project' => 'my_stack', 'files' => ["$tmp/compose.yaml"]]]];
    $plan = ['time' => time() + 60, 'docker_service' => true, 'vm_service' => true, 'shares' => [['name' => 'media', 'exists' => true], ['name' => 'Filme', 'exists' => false]],
             'containers' => [['name' => 'web', 'project' => '']], 'vms' => [['name' => 'win']]];
    $lost = function (?array $p, int $plans = 2) use ($fill, $h): array {
        $fill();
        $g = [];
        for ($i = 0; $i < $plans; $i++) {
            $g = [...$g, ...backupDeclineForget($p === null ? null : ['time' => $p['time'] + $i * 60] + $p, $h)];
        }
        sort($g);
        $left = array_keys(backupDeclined());
        return [$g, count($left)];
    };
    try {
        $ini(['media', 'appdata']);
        same('second time, declined: share, app and VM gone — forgotten; those there, a stack brought down and the general settings stay',
            [['app|gone|kopia', 'share|Filme|mode', 'vm|old|mode'], 6], $lost($plan));
        same('second time, declined: one plan without them is no end of an app or a VM (being made anew just then) — only the share\'s goes', [['share|Filme|mode'], 8], $lost($plan, 1));
        $fill();
        backupDeclineForget($plan, $h);
        backupDeclineForget($plan, $h);                                                       // the same plan looked at again
        backupDeclineForget(['time' => $plan['time'] + 60, 'containers' => [...$plan['containers'], ['name' => 'gone', 'project' => '']]] + $plan, $h);
        $g = backupDeclineForget(['time' => $plan['time'] + 120] + $plan, $h);
        same('second time, declined: … nor the same plan twice; back in between — it starts anew', [false, true], [in_array('app|gone|kopia', $g, true), isset(backupDeclined()['app|gone|kopia'])]);
        same('second time, declined: Docker answers with not one container (its image made anew) — nothing of the apps', [['share|Filme|mode', 'vm|old|mode'], 7], $lost(['containers' => []] + $plan));
        same('second time, declined: Docker and the VM service switched off say nothing about apps and VMs', [['share|Filme|mode'], 8],
            $lost(['docker_service' => false, 'vm_service' => false, 'containers' => [], 'vms' => []] + $plan));
        same('second time, declined: an older engine\'s plan (no word about the services) — nothing of theirs', [['share|Filme|mode'], 8], $lost(array_diff_key($plan, ['docker_service' => 1, 'vm_service' => 1])));
        $ini(['media', 'appdata', 'Filme']);
        same('second time, declined: the share listed by Unraid (its pool only sleeps) — stays', [[], 9], $lost(['containers' => null, 'vms' => null] + $plan));
        $ini(['media', 'appdata']);
        touch("$tmp/shares/Filme.cfg");
        same('second time, declined: not listed but its cfg on the flash (its pool isn\'t there now) — stays', [[], 9], $lost(['containers' => null, 'vms' => null] + $plan));
        unlink("$tmp/shares/Filme.cfg");
        $array = false;
        same('second time, declined: the array stopped — nothing is known, nothing forgotten', [[], 9], $lost(['containers' => null, 'vms' => null] + $plan));
        $array = true;
        same('second time, declined: declined after that plan was made — stays', [[], 9], $lost(['time' => time() - 3600] + $plan));
        file_put_contents("$tmp/shares.ini", '');
        same('second time, declined: Unraid\'s list empty — nothing forgotten', [[], 9], $lost(['containers' => null, 'vms' => null] + $plan));
        // between two plans: the share deleted in Unraid (his tick), a new one of the same name later is proposed again
        $fill();
        $ini(['media', 'appdata', 'Filme']);
        $memo = $GLOBALS['backupSharesMemo'] ?? null;
        $GLOBALS['backupSharesMemo'] = [];
        file_put_contents("$tmp/backup.json", '{}');
        $tick = $h + ['state_file' => "$tmp/backup.json", 'hired' => fn (): bool => true, 'scan' => fn (): array => []];
        backupSharesTick(100.0, $tick);
        $before = isset(backupDeclined()['share|Filme|mode']);
        $ini(['media', 'appdata']);
        backupSharesTick(200.0, $tick);
        backupSharesTick(203.0, $tick);
        $ini(['media', 'appdata', 'Filme']);
        backupSharesTick(300.0, $tick);
        backupSharesTick(303.0, $tick);
        same('second time, declined: the share deleted and made anew without a plan between — the old «Leave out» is gone', [true, false, true],
            [$before, isset(backupDeclined()['share|Filme|mode']), isset(backupDeclined()['share|media|mode'])]);
        $GLOBALS['backupSharesMemo'] = $memo;
    } finally {
        if ($keep === null) {
            unset($GLOBALS['backupDeclineDir']);
        } else {
            $GLOBALS['backupDeclineDir'] = $keep;
        }
    }
}

/** Ms. Protocolli's warning about a full /var/log: Unraid didn't take it — again at the next look, three times in all */
function testSecondTimeLogs(): void
{
    $tmp = hardeningTmp('second-logs');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    @mkdir("$tmp/log", 0755, true);
    @mkdir("$tmp/proc/net", 0755, true);
    file_put_contents("$tmp/log/big", str_repeat("a line\n", 4000));
    file_put_contents("$tmp/notify", "#!/bin/bash\necho call >>" . escapeshellarg("$tmp/calls") . "\nexit \$(cat " . escapeshellarg("$tmp/exit") . ")\n");
    chmod("$tmp/notify", 0755);
    $env = [getenv('OFFICE_NOTIFY_BIN'), getenv('OFFICE_NOTIFY_STAMP')];
    putenv("OFFICE_NOTIFY_BIN=$tmp/notify");
    putenv("OFFICE_NOTIFY_STAMP=$tmp/second");
    @mkdir("$tmp/centre", 0700, true);
    putenv("OFFICE_NOTIFY_HOME=$tmp/centre");
    $keep = array_intersect_key($GLOBALS, array_flip(['logsFlood', 'logsFloodFile', 'logsFloodCatchFile', 'logsFloodRoot', 'logsFloodProc']));
    unset($GLOBALS['logsFlood']);
    [$GLOBALS['logsFloodFile'], $GLOBALS['logsFloodCatchFile'], $GLOBALS['logsFloodRoot'], $GLOBALS['logsFloodProc']] = ["$tmp/flood.json", "$tmp/catch.json", "$tmp/log", "$tmp/proc"];
    $t = 1_800_000_000;
    $look = function (int $pct, int $s) use ($t, $tmp): array {
        logsFloodLook(['ok' => true, 'own' => true, 'pct' => $pct, 'used' => $pct * 1000, 'total' => 100000], $t + $s);
        return [count(@file("$tmp/calls") ?: []), ($GLOBALS['logsFlood']['told'] ?? null) !== null];
    };
    try {
        file_put_contents("$tmp/exit", '1');
        same('second time, full log: Unraid\'s script fails — not told, again at the next look', [[1, false], [2, false]], [$look(95, 0), $look(95, 60)]);
        unset($GLOBALS['logsFlood']);                   // the agent restarted: the tries lie in RAM
        file_put_contents("$tmp/exit", '0');
        same('second time, full log: … it works again (after a restart of the agent): told, then quiet', [[3, true], [3, true]], [$look(95, 120), $look(95, 180)]);
        file_put_contents("$tmp/exit", '1');
        $look(50, 240);
        @unlink("$tmp/centre/notify-guard");            // (the same words within 20 h are counted, not sent: the centre's own rule)
        $got = [$look(95, 300), $look(95, 360), $look(95, 420), $look(95, 480), $look(95, 540)];
        same('second time, full log: emptied and full again — never taken: three tries, then it rests', [4, 5, 6, 6, 6], array_column($got, 0));
    } finally {
        foreach (['logsFlood', 'logsFloodFile', 'logsFloodCatchFile', 'logsFloodRoot', 'logsFloodProc'] as $k) {
            unset($GLOBALS[$k]);
        }
        foreach ($keep as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        putenv('OFFICE_NOTIFY_HOME');
        putenv($env[0] === false ? 'OFFICE_NOTIFY_BIN' : "OFFICE_NOTIFY_BIN=$env[0]");
        putenv($env[1] === false ? 'OFFICE_NOTIFY_STAMP' : "OFFICE_NOTIFY_STAMP=$env[1]");
    }
}

/**
 * A title Plex converts counts as playing in Jack Streamer's own run, the joint run's part of it and his let-go too (2.0.3): Plex
 * names no file then, so until now it went back to the array while it played. Nobody names the file: nothing goes back at all, said.
 */
function testSecondTimeJackRunConverted(): void
{
    $w = hardeningTmp('second-jack-run');
    $session = ['ratingKey' => '17', 'key' => '/library/metadata/17', 'type' => 'movie', 'title' => 'Alt', 'Session' => ['id' => 'ps1'], 'User' => ['id' => '1', 'title' => 'anna'],
        'Player' => ['state' => 'playing'], 'TranscodeSession' => ['videoDecision' => 'copy', 'audioDecision' => 'copy'],
        'Media' => [['id' => '41', 'selected' => true, 'Part' => [['id' => '52', 'decision' => 'transcode', 'selected' => true]]]]];
    $title = ['MediaContainer' => ['size' => 1, 'Metadata' => [['ratingKey' => '17', 'type' => 'movie', 'Media' => [['id' => 41, 'Part' => [['id' => 52, 'file' => '/data/Filme/Alt/alt.mkv', 'size' => 500]]]]]]]];
    $world = function (?array $meta, string $mode, ?array $playing = null) use ($w, $session, $title): array {
        $session = $playing ?? $session;
        exec('rm -rf ' . escapeshellarg($w) . '/*');
        foreach (['pool/Filme/Alt', 'pool/Filme/Weg', 'user0/Filme', 'user', 'data', 'disk2/Filme'] as $d) {
            @mkdir("$w/$d", 0777, true);
        }
        file_put_contents("$w/pool/Filme/Alt/alt.mkv", str_repeat('x', 500));
        file_put_contents("$w/pool/Filme/Weg/weg.mkv", str_repeat('x', 300));
        file_put_contents("$w/data/mediacache_exclude.txt", "$w/pool/Filme/Alt/alt.mkv\n$w/pool/Filme/Weg/weg.mkv\n");
        file_put_contents("$w/data/mediacache_settings.json", json_encode(['cache_path' => "$w/pool", 'array_path' => "$w/user0", 'user_path' => "$w/user", 'array_disks_glob' => "$w/disk[0-9]*",
            'cleanup_tool' => 'rsync', 'min_free_percent' => 1, 'shares_cfg_dir' => "$w/none",
            'instances' => [['servername' => 'Plex', 'type' => 'plex', 'url' => 'http://plex', 'api_key' => 'pk', 'path_mappings' => ['/data' => "$w/user"]]]], JSON_UNESCAPED_SLASHES));
        $answers = [['http://plex/status/sessions', 'pk', ['MediaContainer' => ['size' => 1, 'Metadata' => [$session]]]], ['https://plex.tv/api/v2/user', 'pk', ['id' => 111, 'title' => 'Chef']],
            ['http://plex/', 'pk', ['MediaContainer' => ['machineIdentifier' => 'mid']]], ['https://plex.tv/api/servers/mid/shared_servers', 'pk', '<MediaContainer/>'],
            ...array_fill(0, 2, ['http://plex/library/onDeck', 'pk', ['MediaContainer' => ['size' => 0, 'Metadata' => []]]])];
        if (is_string($meta['raw'] ?? null)) {
            $meta = $meta['raw'];
        }
        if ($meta !== null) {
            $answers[] = ['http://plex/library/metadata/17', 'pk', $meta];
        }
        $env = ['MEDIACACHE_DIR' => "$w/data"];
        $cfg = jackPlanConfig("$w/data/mediacache_settings.json", $env);
        $host = jackPlanTestTape("$w/t.jsonl", $answers, ["$w/pool" => [1000000, 900000]]);
        $said = [];
        $say = function (string $level, string $line) use (&$said): void { $said[] = $line; };
        $d = $mode === 'run' ? jackPlanDecide($cfg, $env, $host, JACK_PLAN_PLEX_TV, $say) : jackPlanReleaseDecide($cfg, $env, $host, JACK_PLAN_PLEX_TV, $say);
        return [array_map(fn (string $p): string => basename($p), $d['cleanup']), array_map(fn (string $p): string => basename($p), array_values($d['protected'])),
                (bool) array_filter($said, fn (string $l): bool => str_contains($l, 'ohne dass Plex die Datei nennt')), $d['silent'] ?? !$d['sessions_ok']];
    };
    foreach (['run', 'release'] as $mode) {
        same("second time, $mode: a film being converted stays on the pool, only the other goes back", [['weg.mkv'], ['alt.mkv'], false, false], $world($title, $mode));
        same("second time, $mode: its file not to be had — nothing goes back, said; no server is called silent", [[], ['alt.mkv', 'weg.mkv'], true, false], $world(null, $mode));
        $other = $title;
        $other['MediaContainer']['Metadata'][0]['Media'][0]['Part'][0]['id'] = 53;
        same("second time, $mode: the title answers, none of its versions is the session's — all of the title's files stay, the rest goes back", [['weg.mkv'], ['alt.mkv'], false, false], $world($other, $mode));
        // two versions, the session names the one that does NOT play: both stay
        $two = $title;
        $two['MediaContainer']['Metadata'][0]['Media'] = [['id' => 40, 'Part' => [['id' => 51, 'file' => '/data/Filme/Alt/alt 4K.mkv']]], ['id' => 41, 'Part' => [['id' => 52, 'file' => '/data/Filme/Alt/alt.mkv']]]];
        $both = ['Media' => [['id' => '40', 'Part' => [['id' => '51', 'file' => '/data/Filme/Alt/alt 4K.mkv']]], $session['Media'][0]]] + $session;
        same("second time, $mode: two versions, the session names the file of the other one — the one being converted stays", [['weg.mkv'], ['alt.mkv'], false, false], $world($two, $mode, $both));
        same("second time, $mode: the title's answer unreadable — no crash, nothing goes back", [[], ['alt.mkv', 'weg.mkv'], true, false], $world(['raw' => '<html>'], $mode));
        same("second time, $mode: the next run without that playback — free again", [['alt.mkv', 'weg.mkv'], [], false, false], $world(null, $mode, ['TranscodeSession' => null, 'Media' => []] + $session));
    }
    exec('rm -rf ' . escapeshellarg($w) . '/*');
}

/** Mr. Restori's own look at a partner's copies: asked «in the future» (the clock was ahead) — due, never at rest until then */
function testSecondTimePartnerLook(): void
{
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore-partner.php');
    preg_match('/^function rspTick\(.*?^\}/ms', $src, $m);
    $tick = $m[0] ?? '';
    check('second time, partner copies: the time of the last question goes through clockPast(), for «due» and for «a run sent since»',
        substr_count($tick, "\$h['tried']") === 1 && str_contains($tick, "\$tried = clockPast((int) (\$h['tried'] ?? 0), \$now);") && str_contains($tick, '$age = $now - $tried;') && str_contains($tick, 'min($asked, $tried)'));
    $now = 1_800_000_000;
    same('second time, partner copies: a year ahead — never asked; an hour ago — an hour', [0, $now - 3600], [clockPast($now + 365 * 86400, $now), clockPast($now - 3600, $now)]);
}
