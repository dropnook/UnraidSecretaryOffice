<?php
declare(strict_types=1);

/*
 * Jack Streamer «live» (GitHub issue #24, 2026-12-02): what plays right now from the array is fetched onto the pool, and —
 * when the user switches that on too — the running playback is made to read the pool copy, so the array disk can sleep
 * during the film. Off by default. The owner's limits: nothing that relies on RAM (page cache), no server restart.
 *
 * The switch (round 8, the owner's decision 2026-12-04: gdb only): inside Unraid's shfs with gdb (jack-gdb.php) — the
 * player notices nothing, for every player and server, conversions too. Without gdb (off, not there, not running here,
 * refused) nothing else is done: the running playback reads the array copy to its end, the next one reads the pool. The
 * ways of rounds 1–6 (cutting the player's connection, ending the server's conversion, the players he met, «don't
 * interrupt», the notification about a player) are gone.
 *
 * Three settings in his setup («More»): `live` (off), `live_wait` (minutes a playback must run before he fetches it, 1–30,
 * 2), `live_switch` (off: «switch the running playback inside Unraid (loads gdb)»). The parts:
 *
 *   the look     every JACK_LIVE_EVERY s while `live` is on and none of his runs (nor a fetch) goes: his tick starts ONE
 *                child `php agent.php job jack-playing` (jackLiveLookJob()) — the servers' sessions, the candidate
 *                (jackLiveCandidates()), and for one whose wait is over the fetch job via hostLaunch()
 *   the fetch    `php agent.php job embycache live` (the plugin-update guard's pattern covers it): his run's refusals
 *                (jackRunCheck(), Unraid's mover, a backup's local part, Ms. Moverelli), then MediaCache's run in its
 *                mode `--live` (jack-run.php: the run's own copy routine for this one file, his lock, his list)
 *   the switch   only with `live_switch`, only after a fetch that passed its size check: jackLiveSwitch() → jackGdbSwitch()
 *
 * Files: RAM (RUNDIR_FILES) jack-playing-seen.json (first seen per session and item), jack-playing-ask.json (the candidate
 * handed to the fetch), jack-playing-run.json (the fetch at work); his data folder live.json (what he fetched, ≤ 20),
 * live-status.json (the fetch's result as the run wrote it). A live-players.json of rounds 5–7 is read by nothing.
 */

const JACK_LIVE_EVERY      = 60;          // s between two looks
const JACK_LIVE_WAIT       = 2;           // minutes a playback must run (the default)
const JACK_LIVE_WAIT_MAX   = 30;
const JACK_LIVE_SEEN       = 'jack-playing-seen.json';
const JACK_LIVE_ASK        = 'jack-playing-ask.json';
const JACK_LIVE_RUN        = 'jack-playing-run.json';
const JACK_LIVE_TRIED      = 'jack-playing-tried.json';   // playbacks a fetch was attempted for (the fetch job writes it)
const JACK_LIVE_ASK_FRESH  = 600;         // s an ask may wait for its job (monotonic)
const JACK_LIVE_LOOK_MAX   = 300;         // s a look child may take before his tick ends it
const JACK_LIVE_JOB        = 'jack-playing';
const JACK_LIVE_LOG        = 'live.json';
const JACK_LIVE_STATUS     = 'live-status.json';
const JACK_LIVE_KEEP       = 20;          // fetches kept for his page
const JACK_LIVE_SEEN_MAX   = 50;          // sessions remembered between two looks
const JACK_LIVE_TYPES      = ['emby', 'jellyfin', 'plex'];
const JACK_LIVE_STOP       = 'jack-playing-stop.json';   // RAM: a waiting run asks the fetch to stop after its current file
const JACK_LIVE_HOLD_MAX   = 3600;        // s a run waits for a live fetch (round 5, the owner: 60 min); then the fetch is told to stop
const JACK_LIVE_HOLD_STOP  = 1800;        // s more for the file in flight after that; then that copy is ended hard (as at an array stop)
const JACK_LIVE_HOLD_END   = 60;          // s for the fetch to end after that; still there: the run doesn't start (never beside a copy)
const JACK_LIVE_HOLD_EVERY = 5;           // s between two looks while a run waits
const JACK_LIVE_HOLDERS    = ['jack', 'moverelli', 'backup'];

$GLOBALS['jackLiveLook'] = null;         // the look child at work: ['process', 'since'] — null otherwise
$GLOBALS['jackLiveLast'] = 0;            // when the last look was started (hrtime, s)

// ===================================================================== the settings

/**
 * The three settings as they are meant: off unless a real true; the wait an int 1–30 (else the default); the switch
 * (inside Unraid with gdb — round 8: the only way) only with «live». A `live_gdb` of round 7 is read by nothing.
 */
function jackLiveSettings(?array $s): array
{
    $wait = $s['live_wait'] ?? null;
    $on = ($s['live'] ?? null) === true;
    return ['on' => $on, 'wait' => is_int($wait) && $wait >= 1 && $wait <= JACK_LIVE_WAIT_MAX ? $wait : JACK_LIVE_WAIT,
            'switch' => $on && ($s['live_switch'] ?? null) === true];
}

/** jackSave()'s strict check of the three (a key missing keeps what is saved): booleans only, the wait an int 1–30 */
function jackLiveSaveCheck(array $in): void
{
    foreach (['live', 'live_switch'] as $k) {
        if (array_key_exists($k, $in) && !is_bool($in[$k])) {
            throw new Problem('bad_request');
        }
    }
    if (array_key_exists('live_wait', $in) && (!is_int($in['live_wait']) || $in['live_wait'] < 1 || $in['live_wait'] > JACK_LIVE_WAIT_MAX)) {
        throw new Problem('bad_request');
    }
}

// ===================================================================== who plays what (the servers' sessions)

/** A short text from a server's answer (a name, a version): a string, at most $max characters, no control characters */
function jackLiveText(mixed $v, int $max = 80): string
{
    return is_scalar($v) ? mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub((string) $v, 'UTF-8'))), 0, $max) : '';
}

/**
 * One server's sessions — every one, also those playing no file: {id, user_id, user, item, title, path ('' when it plays
 * no file), paused, method (direct|transcode — shown on his page), client, device, kind, name, series, series_id, season,
 * episode}. The play method: Jellyfin/Emby
 * transcode while the server's ffmpeg holds the file (TranscodingInfo there, or PlayMethod «Transcode»; a direct stream
 * through ffmpeg is that too), else direct; Plex transcode while a TranscodeSession is there or the part's decision is
 * «transcode», else direct. $raw: Jellyfin/Emby /Sessions (a list), Plex /status/sessions' MediaContainer.
 *
 * @return list<array<string, mixed>>
 */
function jackLiveSessions(string $type, mixed $raw): array
{
    $out = [];
    if ($type === 'plex') {
        foreach ((array) (is_array($raw) ? ($raw['Metadata'] ?? []) : []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $part = (array) ($m['Media'][0]['Part'][0] ?? []);
            $path = is_string($part['file'] ?? null) ? $part['file'] : '';
            $player = (array) ($m['Player'] ?? []);
            $show = jackLiveText($m['grandparentTitle'] ?? '', 120);
            $out[] = ['id' => jackLiveText($m['Session']['id'] ?? ($m['sessionKey'] ?? ''), 64), 'user_id' => jackLiveText($m['User']['id'] ?? '', 64),
                'user' => jackLiveText($m['User']['title'] ?? ''), 'item' => jackLiveText($m['ratingKey'] ?? '', 64),
                'title' => ($show !== '' ? "$show – " : '') . jackLiveText($m['title'] ?? '', 120), 'path' => $path,
                'paused' => ($player['state'] ?? '') === 'paused',
                'method' => isset($m['TranscodeSession']) || ($part['decision'] ?? '') === 'transcode' ? 'transcode' : 'direct',
                'client' => jackLiveText($player['product'] ?? ''), 'device' => jackLiveText(($player['title'] ?? '') ?: ($player['platform'] ?? '')),
                'kind' => jackLiveKind($m['type'] ?? ''), 'name' => jackLiveText($m['title'] ?? '', 120), 'series' => $show,
                'series_id' => jackLiveText($m['grandparentRatingKey'] ?? '', 64), 'season' => jackLiveIndex($m['parentIndex'] ?? null),
                'episode' => jackLiveIndex($m['index'] ?? null)];
        }
        return $out;
    }
    foreach (is_array($raw) && array_is_list($raw) ? $raw : [] as $s) {
        if (!is_array($s)) {
            continue;
        }
        $item = is_array($s['NowPlayingItem'] ?? null) ? $s['NowPlayingItem'] : [];
        $path = is_string($item['Path'] ?? null) ? $item['Path'] : '';
        $ps = (array) ($s['PlayState'] ?? []);
        $series = jackLiveText($item['SeriesName'] ?? '', 120);
        $out[] = ['id' => jackLiveText($s['Id'] ?? '', 64), 'user_id' => jackLiveText($s['UserId'] ?? '', 64), 'user' => jackLiveText($s['UserName'] ?? ''),
            'item' => jackLiveText($item['Id'] ?? '', 64), 'title' => ($series !== '' ? "$series – " : '') . jackLiveText($item['Name'] ?? '', 120), 'path' => $path,
            'paused' => ($ps['IsPaused'] ?? false) === true,
            'method' => is_array($s['TranscodingInfo'] ?? null) || ($ps['PlayMethod'] ?? '') === 'Transcode' ? 'transcode' : 'direct',
            'client' => jackLiveText($s['Client'] ?? ''), 'device' => jackLiveText($s['DeviceName'] ?? ''),
            'kind' => jackLiveKind($item['Type'] ?? ''), 'name' => jackLiveText($item['Name'] ?? '', 120), 'series' => $series,
            'series_id' => jackLiveText($item['SeriesId'] ?? '', 64), 'season' => jackLiveIndex($item['ParentIndexNumber'] ?? null),
            'episode' => jackLiveIndex($item['IndexNumber'] ?? null)];
    }
    return $out;
}

/** What the item is (round 6: a film, an episode — the runs' rules differ): movie|episode|'' */
function jackLiveKind(mixed $v): string
{
    return match (is_string($v) ? strtolower($v) : '') { 'movie' => 'movie', 'episode' => 'episode', default => '' };
}

/** A season's or an episode's number: an int ≥ 0, else null */
function jackLiveIndex(mixed $v): ?int
{
    return is_int($v) && $v >= 0 ? $v : (is_string($v) && preg_match('/^\d{1,5}$/D', $v) ? (int) $v : null);
}

/** The monotonic clock in whole seconds (CLAUDE.md: waits and deadlines never on the wall clock) */
function jackLiveMono(): int
{
    return intdiv(hrtime(true), 1_000_000_000);
}

/** One server's sessions asked (Jellyfin/Emby /Sessions, Plex /status/sessions) through the plan's client — null: no answer */
function jackLiveAsk(array $inst, array $cfg, JackPlanHost $host): ?array
{
    try {
        $api = JackPlanServer::forInstance($inst, $cfg['api_timeout'], $host);
        $raw = json_decode((string) json_encode($api->get($inst['type'] === 'plex' ? '/status/sessions' : '/Sessions')), true);
        return jackLiveSessions($inst['type'], $raw);
    } catch (JackPlanApiError | JackPlanCrash) {
        return null;
    }
}

// ===================================================================== the look: which playback to fetch

/** A session's key between two looks: the server, the session, the item (another film in the same session starts anew) */
function jackLiveKey(int $inst, array $s): string
{
    return "$inst|{$s['id']}|{$s['item']}";
}

/**
 * The candidate, pure. $looked: [{inst, server, type, url, sessions (null: no answer)}]; $seen: key => {first} from the look
 * before, on the monotonic clock (a session not seen now, or paused, starts anew); $o: now (monotonic s), tried (keys of
 * playbacks a fetch was attempted for — written by the fetch job only, never for a refusal because something else was at
 * work: round 2, A5), wait (s), valid (the people he looks after; [] =
 * everyone), busy (one of his runs, a fetch, Ms. Moverelli at work: nobody is a candidate, the count goes on), and the
 * lookups, asked in this order and only as far as needed: rel(inst, path) → his share's relative path or null; on_pool(rel);
 * disk(rel) → «diskN» (system.LOCATION) or null; size(rel, disk) → bytes or null; room(size) → null (fits) or why not.
 * Among those that pass, the one playing longest. Answer: {candidate: ?{inst, server, type, url, session, rel, disk, size},
 * seen, why: key => why not}.
 */
function jackLiveCandidates(array $looked, array $seen, array $o): array
{
    $now = (int) $o['now'];
    $new = $why = $pass = [];
    foreach ($looked as $l) {
        foreach ($l['sessions'] ?? [] as $s) {
            if ($s['path'] === '') {
                continue;                                  // plays no file (idle, live TV): never a candidate
            }
            $key = jackLiveKey((int) $l['inst'], $s);
            if ($s['paused']) {
                $why[$key] = 'paused';                     // a pause starts the count again
                continue;
            }
            $was = $seen[$key] ?? null;
            $new[$key] = ['first' => is_int($was['first'] ?? null) && $was['first'] <= $now ? $was['first'] : $now];
            if ($o['valid'] && !in_array($s['user_id'], $o['valid'], true)) {
                $why[$key] = 'not_his';
                continue;
            }
            $rel = ($o['rel'])((int) $l['inst'], $s['path']);
            if ($rel === null) {
                $why[$key] = 'not_his_share';
                continue;
            }
            if ($now - $new[$key]['first'] < (int) $o['wait']) {
                $why[$key] = 'waiting';
                continue;
            }
            if (in_array($key, $o['tried'] ?? [], true)) {
                $why[$key] = 'tried';                      // a fetch attempted in this playback: never again in it
                continue;
            }
            if (!empty($o['busy'])) {
                $why[$key] = 'busy';
                continue;
            }
            $pass[] = [$new[$key]['first'], $key, $l, $s, $rel];
        }
    }
    usort($pass, fn (array $a, array $b): int => $a[0] <=> $b[0] ?: strcmp($a[1], $b[1]));
    $candidate = null;
    foreach ($pass as [, $key, $l, $s, $rel]) {
        if ($candidate !== null) {
            $why[$key] = 'one_at_a_time';
            continue;
        }
        if (($o['on_pool'])($rel)) {
            $why[$key] = 'on_pool';
            continue;
        }
        $disk = ($o['disk'])($rel);
        $size = $disk === null ? null : ($o['size'])($rel, $disk);
        if ($disk === null || $size === null) {
            $why[$key] = 'not_on_array';
            continue;
        }
        $room = ($o['room'])($size);
        if ($room !== null) {
            $why[$key] = $room;
            continue;
        }
        $candidate = ['inst' => (int) $l['inst'], 'server' => (string) $l['server'], 'type' => (string) $l['type'], 'url' => (string) $l['url'],
                      'session' => $s, 'rel' => $rel, 'disk' => $disk, 'size' => $size];
    }
    if (count($new) > JACK_LIVE_SEEN_MAX) {
        uasort($new, fn (array $a, array $b): int => $b['first'] <=> $a['first']);
        $new = array_slice($new, 0, JACK_LIVE_SEEN_MAX, true);
    }
    return ['candidate' => $candidate, 'seen' => $new, 'why' => $why];
}

/** Room on the pool for one more file: Ms. Moverelli's limit (or his own minimum free space) after it, and his budget in total */
function jackLiveRoom(array $cfg, JackPlanHost $host, int $size, int $held): ?string
{
    if (jackPlanFreeAfter($cfg['cache_path'], $size, 0, $host) < (float) $cfg['min_free_percent']) {
        return 'room';
    }
    return $cfg['cache_budget_bytes'] > 0 && $held + $size > $cfg['cache_budget_bytes'] ? 'budget' : null;
}

/** What his list holds on the pool now (its files' section): bytes — a stat on the pool only */
function jackLiveHeld(string $list): int
{
    $held = 0;
    foreach (jackListRead($list)[0] as $p) {
        $held += (int) @filesize($p);
    }
    return $held;
}

/** The disk a file of the array lies on: Unraid's system.LOCATION through /mnt/user — no other disk asked; null unless one «diskN» */
function jackLiveDisk(array $cfg, string $rel, ?callable $run = null): ?string
{
    [$exit, $out] = ($run ?? 'run')(['getfattr', '--only-values', '-n', 'system.LOCATION', jpJoin($cfg['user_path'], $rel)], 10);
    $name = trim((string) $out, "\0 \n");
    return $exit === 0 && preg_match('/^disk\d{1,3}$/D', $name) ? $name : null;
}

/** The file on that disk (Unraid's /mnt/diskN beside the disks' glob) */
function jackLiveOnDisk(array $cfg, string $disk, string $rel): string
{
    return jpJoin(dirname(jpNorm($cfg['array_disks_glob'])) . "/$disk", $rel);
}

/** MediaCache's settings as the run reads them, with the run's environment (Ms. Moverelli's limit when she has one) */
function jackLiveConfig(string $dir, array $env): array
{
    return jackPlanConfig("$dir/mediacache_settings.json", $env);
}

/**
 * php agent.php job jack-playing: one look — every server asked, the first seen kept in RAM, a candidate handed to the
 * fetch job (one at a time; an ask its job hasn't taken yet counts as busy). $o (the tests): dir, run_dir, host
 * (JackPlanHost: the tape), busy (callable), env, disk (callable rel → disk), launch (callable), now (monotonic s), time.
 */
function jackLiveLookJob(array $o = []): int
{
    $dir = $o['dir'] ?? JACK_DATA;
    $runDir = $o['run_dir'] ?? RUN_DIR;
    $settings = jackReadSettings($dir);
    $live = jackLiveSettings($settings);
    if (!$live['on'] || !jackConfigured($settings)) {
        @unlink("$runDir/" . JACK_LIVE_SEEN);
        return 0;
    }
    $now = $o['now'] ?? jackLiveMono();
    $pending = readJson("$runDir/" . JACK_LIVE_ASK);
    $busy = (is_int($pending['asked'] ?? null) && $now - $pending['asked'] >= 0 && $now - $pending['asked'] < JACK_LIVE_ASK_FRESH)
        || ($o['busy'] ?? fn (): bool => jackAnyRunning() || jackLiveRunning($runDir) || jackLiveHolder($runDir) !== null || (function_exists('moverelliBusy') && moverelliBusy()))();
    try {
        $env = $o['env'] ?? (jackRunEnv($settings) + (jackPoolLook($settings, false)['env'] ?? []));
        $cfg = jackLiveConfig($dir, array_map('strval', $env));
    } catch (Throwable $e) {
        logLine("Jack Streamer: live look skipped — his settings: {$e->getMessage()}");
        return 1;
    }
    $host = $o['host'] ?? new JackPlanLive($env);
    $looked = [];
    foreach ($cfg['instances'] as $n => $inst) {
        $looked[] = ['inst' => $n, 'server' => jpStr($inst['servername']), 'type' => $inst['type'], 'url' => $inst['url'], 'sessions' => jackLiveAsk($inst, $cfg, $host)];
    }
    $seen = readJson("$runDir/" . JACK_LIVE_SEEN);
    $list = "$dir/mediacache_exclude.txt";
    $r = jackLiveCandidates($looked, is_array($seen) ? $seen : [], [
        'now' => $now, 'tried' => array_keys(jackLiveTried($runDir)), 'wait' => $live['wait'] * 60, 'valid' => array_map('strval', $cfg['valid_users']), 'busy' => $busy,
        'rel' => function (int $n, string $path) use ($cfg): ?string {
            $inst = $cfg['instances'][$n];
            $rel = (new JackPlanLocations($cfg, $inst['_mappings'], $inst['_skip']))->relFromDocker($path);
            return $rel !== null && $rel !== '' && mb_check_encoding($rel, 'UTF-8') && !in_array('..', explode('/', $rel), true) ? $rel : null;
        },
        'on_pool' => fn (string $rel): bool => file_exists(jpJoin($cfg['cache_path'], $rel)),
        'disk' => $o['disk'] ?? fn (string $rel): ?string => jackLiveDisk($cfg, $rel),
        'size' => function (string $rel, string $disk) use ($cfg): ?int {
            $f = jackLiveOnDisk($cfg, $disk, $rel);
            clearstatcache(true, $f);
            return is_file($f) ? (int) filesize($f) : null;
        },
        'room' => fn (int $size): ?string => jackLiveRoom($cfg, $host, $size, jackLiveHeld($list)),
    ]);
    $c = $r['candidate'];
    writeAtomic("$runDir/" . JACK_LIVE_SEEN, jsonEncode($r['seen']), 0600, 0, 0);
    if ($c === null) {
        return 0;
    }
    writeAtomic("$runDir/" . JACK_LIVE_ASK, jsonEncode(['v' => 1, 'asked' => $now, 'time' => $o['time'] ?? time()] + $c), 0600, 0, 0);
    logLine("Jack Streamer: live — {$c['session']['user']} plays {$c['rel']} from {$c['disk']}: fetching it onto the pool");
    try {
        ($o['launch'] ?? fn () => hostLaunch('jack-live', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'embycache', 'live']))();
    } catch (Problem $p) {
        @unlink("$runDir/" . JACK_LIVE_ASK);
        logLine("Jack Streamer: live — the fetch could not be started ({$p->key})");
        return 1;
    }
    return 0;
}

// ===================================================================== the agent's side: his tick

/**
 * The fetch at work (its marker in RAM: pid, boot, since) — a marker of another boot or of a process gone is none. $alive
 * (the tests): pid → is it a fetch job still at work
 */
function jackLiveRunning(?string $runDir = null, ?callable $alive = null): bool
{
    $m = readJson(($runDir ?? RUN_DIR) . '/' . JACK_LIVE_RUN);
    $pid = (int) ($m['pid'] ?? 0);
    if ($alive !== null) {
        return $pid > 1 && $alive($pid);
    }
    return $pid > 1 && ($m['boot'] ?? '') === jackBootId() && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'agent.php');
}

/** Playbacks a fetch was attempted for: key => monotonic time (the fetch job's file) */
function jackLiveTried(string $runDir = RUN_DIR): array
{
    $t = readJson("$runDir/" . JACK_LIVE_TRIED);
    return is_array($t) ? array_filter($t, 'is_int') : [];
}

/** One more playback attempted (newest JACK_LIVE_SEEN_MAX kept) */
function jackLiveTriedAdd(string $runDir, string $key, int $now): void
{
    $t = [$key => $now] + jackLiveTried($runDir);
    arsort($t);
    writeAtomic("$runDir/" . JACK_LIVE_TRIED, jsonEncode(array_slice($t, 0, JACK_LIVE_SEEN_MAX, true)), 0600, 0, 0);
}

/** @return list<string> */
function jackLiveLookCommand(): array
{
    return $GLOBALS['jackLiveLookCommand'] ?? ['nice', '-n', '10', PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', JACK_LIVE_JOB];
}

/**
 * His tick: while a look goes only its end is taken up; otherwise once every JACK_LIVE_EVERY s (the monotonic clock) his
 * settings are read and — «live» on, none of his runs and no fetch at work — ONE look started as a child of its own.
 */
function jackLiveTick(?callable $settings = null, ?callable $busy = null): void
{
    $look = $GLOBALS['jackLiveLook'];
    if ($look !== null) {
        if (proc_get_status($look['process'])['running']) {
            // a look that hangs (a server that never answers): ended after JACK_LIVE_LOOK_MAX s, the next one starts as usual
            if (intdiv(hrtime(true), 1_000_000_000) - $look['since'] > JACK_LIVE_LOOK_MAX) {
                proc_terminate($look['process']);
                logLine('Jack Streamer: live — a look took more than ' . JACK_LIVE_LOOK_MAX . ' s; ended');
            }
            return;
        }
        proc_close($look['process']);
        $GLOBALS['jackLiveLook'] = null;
        return;
    }
    $now = intdiv(hrtime(true), 1_000_000_000);
    if ($GLOBALS['jackLiveLast'] !== 0 && $now - $GLOBALS['jackLiveLast'] < JACK_LIVE_EVERY) {
        return;
    }
    $GLOBALS['jackLiveLast'] = $now;
    if (!jackLiveSettings(($settings ?? 'jackReadSettings')())['on'] || ($busy ?? fn (): bool => jackAnyRunning() || jackLiveRunning() || jackLiveHolder() !== null)()) {
        return;
    }
    $pipes = [];
    $process = proc_open(jackLiveLookCommand(), [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    if (is_resource($process)) {
        $GLOBALS['jackLiveLook'] = ['process' => $process, 'since' => $now];
    }
}

// ===================================================================== a run that comes due while a fetch copies (round 5/6, 2b)

/**
 * A run of his, the joint run with Ms. Moverelli or a backup's local part comes due while a live fetch copies: it waits —
 * never skipped. At most JACK_LIVE_HOLD_MAX s; then the fetch is told to stop after its current file (MEDIACACHE_STOP: the
 * rest stays on the array) and the run waits for that file, at most JACK_LIVE_HOLD_STOP s more. Still copying then: the copy
 * is ended hard (`"hard": true` — jack-run.php ends rsync as at an array stop: its temporary file gone, the source on the
 * array, nothing on his list) and the run waits until the fetch has ended, at most JACK_LIVE_HOLD_END s. Not ended by then
 * (a process stuck in the kernel): `stuck` — the caller doesn't start its run (never beside a copy) and says so. The array
 * stopping ends the wait (the fetch ends itself then). From the call until jackLiveHoldEnd() no new fetch starts (the hold's
 * lock in RAM: the look and the fetch job ask jackLiveHolder()). While it really waits, the run shows as waiting
 * (jack-<$wait>-wait.json, why «live» — jackRunWaiting()); $wait '' writes no such file. $who: jack | moverelli | backup.
 * $o (the tests): run_dir, running (callable), now (monotonic s), sleep, array (callable: the array started), max, stop_max,
 * end_max.
 *
 * @return array{waited: int, stopped: bool, hard: bool, stuck: bool, lock: mixed}
 */
function jackLiveHold(string $who, string $wait = '', array $o = []): array
{
    $runDir = $o['run_dir'] ?? RUN_DIR;
    $running = $o['running'] ?? fn (): bool => jackLiveRunning($runDir);
    $now = $o['now'] ?? fn (): int => jackLiveMono();
    $sleep = $o['sleep'] ?? fn (int $s) => sleep($s);
    $started = $o['array'] ?? fn (): bool => (readCfg('/var/local/emhttp/var.ini')['fsState'] ?? '') === 'Started';
    $max = (int) ($o['max'] ?? JACK_LIVE_HOLD_MAX);
    $stopMax = (int) ($o['stop_max'] ?? JACK_LIVE_HOLD_STOP);
    $endMax = (int) ($o['end_max'] ?? JACK_LIVE_HOLD_END);
    @mkdir($runDir, 0700, true);
    $lock = in_array($who, JACK_LIVE_HOLDERS, true) ? @fopen("$runDir/jack-live-hold-$who.lock", 'c') : false;
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        $lock = null;          // another job of the same kind holds it already: no new fetch either way
    }
    $out = ['waited' => 0, 'stopped' => false, 'hard' => false, 'stuck' => false, 'lock' => $lock ?: null];
    if (!$running()) {
        return $out;
    }
    $t0 = $now();
    $mark = null;
    if ($wait !== '') {
        $mark = @fopen("$runDir/jack-$wait-wait.lock", 'c');
        if ($mark && flock($mark, LOCK_EX | LOCK_NB)) {
            $wall = time();
            writeAtomic("$runDir/jack-$wait-wait.json", jsonEncode(['pid' => getmypid(), 'since' => $wall, 'until' => $wall + $max, 'next' => $wall + $max,
                'looked' => $wall, 'who' => [], 'why' => 'live']), 0600, 0, 0);
        } elseif ($mark) {
            fclose($mark);
            $mark = null;
        }
    }
    logLine("Jack Streamer: live — a fetch copies; the $who run waits for it (at most " . intdiv($max, 60) . ' min)');
    while ($running()) {
        if (!$started()) {
            break;
        }
        $el = $now() - $t0;
        if (!$out['stopped'] && $el >= $max) {
            writeAtomic("$runDir/" . JACK_LIVE_STOP, jsonEncode(['time' => time(), 'why' => $who]), 0600, 0, 0);
            $out['stopped'] = true;
            logLine("Jack Streamer: live — the $who run waited " . intdiv($el, 60) . ' min; the fetch stops after its current file, the rest stays on the array');
        }
        if ($out['stopped'] && !$out['hard'] && $el >= $max + $stopMax) {
            writeAtomic("$runDir/" . JACK_LIVE_STOP, jsonEncode(['time' => time(), 'why' => $who, 'hard' => true]), 0600, 0, 0);
            $out['hard'] = true;
            logLine("Jack Streamer: live — the $who run waited " . intdiv($el, 60) . ' min; the copy in flight is ended now, its source stays on the array');
        }
        if ($out['hard'] && $el >= $max + $stopMax + $endMax) {
            $out['stuck'] = true;
            logLine("Jack Streamer: live — the fetch didn't end within $endMax s after its copy was ended; the $who run doesn't start beside it");
            break;
        }
        $sleep($out['hard'] ? 1 : JACK_LIVE_HOLD_EVERY);
    }
    $out['waited'] = max(0, $now() - $t0);
    if ($mark !== null) {
        jackWaitEnd($mark, $runDir, $wait);
    }
    return $out;
}

/** The hold let go (the run is done, or shows as running by its own marker) */
function jackLiveHoldEnd(array $hold): void
{
    if (is_resource($hold['lock'] ?? null)) {
        flock($hold['lock'], LOCK_UN);
        fclose($hold['lock']);
    }
}

/** Which run holds back new fetches now (jackLiveHold()): jack | moverelli | backup — or null */
/** Does a waiting or running job of this kind (jack | moverelli | backup) hold its hold now? */
function jackLiveHolds(string $who, ?string $runDir = null): bool
{
    return in_array($who, JACK_LIVE_HOLDERS, true) && flockHeld(($runDir ?? RUN_DIR) . "/jack-live-hold-$who.lock");
}

function jackLiveHolder(?string $runDir = null): ?string
{
    foreach (JACK_LIVE_HOLDERS as $who) {
        if (flockHeld(($runDir ?? RUN_DIR) . "/jack-live-hold-$who.lock")) {
            return $who;
        }
    }
    return null;
}

/** A run's record of its wait (his run list, her night, the backup's word): {seconds, stopped} — nothing when it didn't wait */
function jackLiveHoldNote(array $hold): array
{
    return $hold['waited'] > 0 || $hold['stopped'] ? ['live_wait' => ['seconds' => (int) $hold['waited'], 'stopped' => (bool) $hold['stopped']]
        + (!empty($hold['hard']) ? ['hard' => true] : []) + (!empty($hold['stuck']) ? ['stuck' => true] : [])] : [];
}

/** A run's record of its wait for a live fetch, as the pages read it: {seconds, stopped} or null — only in its shape */
function jackLiveWaitRow(mixed $w): ?array
{
    if (!is_array($w) || !is_int($w['seconds'] ?? null) || $w['seconds'] < 0 || !is_bool($w['stopped'] ?? null)) {
        return null;
    }
    return ['seconds' => $w['seconds'], 'stopped' => $w['stopped']] + (($w['hard'] ?? null) === true ? ['hard' => true] : [])
        + (($w['stuck'] ?? null) === true ? ['stuck' => true] : []);
}

// ===================================================================== the fetch (its own job)

/** The candidate as the look handed it on, only in its shape (a file in RAM, written by the look alone) */
function jackLiveAskOk(mixed $a): bool
{
    $s = is_array($a) ? ($a['session'] ?? null) : null;
    return is_array($a) && ($a['v'] ?? null) === 1 && is_int($a['asked'] ?? null) && is_int($a['inst'] ?? null) && in_array($a['type'] ?? null, JACK_LIVE_TYPES, true)
        && is_string($a['url'] ?? null) && is_string($a['server'] ?? null) && is_string($a['rel'] ?? null) && $a['rel'] !== '' && is_int($a['size'] ?? null)
        && is_string($a['disk'] ?? null) && preg_match('/^disk\d{1,3}$/D', $a['disk']) && is_array($s)
        && !array_diff(['id', 'user_id', 'user', 'item', 'title', 'path', 'method', 'client', 'device'], array_keys($s))
        && in_array($s['method'], ['direct', 'transcode'], true);
}

/**
 * Why a fetch may not go now — the run's refusals (jackRunCheck(): set up, none of his runs, Ms. Moverelli, Unraid's mover
 * schedule and her list), Unraid's mover at work, a backup's local part, his list lost or not written yet (his first real
 * run writes it) — or null
 */
function jackLiveRefusal(?array $settings, string $dir = JACK_DATA): ?string
{
    try {
        jackRunCheck('embycache', 'run');
    } catch (Problem $p) {
        return $p->key;
    }
    if (jackMoverRunning()) {
        return 'jack_mover_running';
    }
    if (function_exists('nightOrderHost') && (nightOrderHost()['backup_holds'])()) {
        return 'jack_backup_running';
    }
    return match (jackListEnsure($settings, $dir)) {
        'lost'    => 'jack_list_lost',
        'pending' => 'jack_live_no_list',
        default   => null,
    };
}

/**
 * MediaCache's run in its mode --live (a process of its own, his run's environment): the playing item and what belongs to
 * it (round 6). $first is called once, as soon as the run says the playing file is on the pool and checked (the switch) —
 * the run copies the rest meanwhile. $stop: the file that asks the run to stop after the current file (MEDIACACHE_STOP).
 * Answer: [exit, its result]
 */
function jackLiveFetch(array $ask, string $dir, ?array $settings, ?callable $first = null, string $stop = ''): array
{
    $status = "$dir/" . JACK_LIVE_STATUS;
    @unlink($status);
    $s = $ask['session'];
    $item = ['inst' => $ask['inst'], 'uid' => $s['user_id'], 'id' => $s['item'], 'kind' => $s['kind'] ?? '', 'path' => $s['path'], 'name' => $s['name'] ?? '',
             'series_id' => $s['series_id'] ?? '', 'series' => $s['series'] ?? '', 'season' => $s['season'] ?? null, 'episode' => $s['episode'] ?? null];
    $env = ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'HOME' => '/root', 'LANG' => 'C.UTF-8']
         + jackRunEnv($settings) + ['MEDIACACHE_RESULT' => $status, 'MEDIACACHE_LIVE_ITEM' => jsonEncode($item)] + ($stop !== '' ? ['MEDIACACHE_STOP' => $stop] : [])
         + jackPoolEnv($settings);
    $out = @fopen("$dir/live-output.txt", 'w');
    $pipes = [];
    $proc = proc_open([PHP_BINARY, __DIR__ . '/jack-run.php', '--live', $ask['rel'], '--disk', $ask['disk']],
        [0 => ['file', '/dev/null', 'r'], 1 => $out ?: ['file', '/dev/null', 'w'], 2 => $out ?: ['file', '/dev/null', 'w']], $pipes, '/', array_map('strval', $env));
    $exit = 127;
    if (is_resource($proc)) {
        $called = $first === null;
        while (true) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exit = $st['exitcode'];
                break;
            }
            if (!$called && (readJson($status)['live']['done'] ?? null) === true) {
                $called = true;
                $first();
                continue;
            }
            usleep(500_000);
        }
        proc_close($proc);
    }
    if ($out) {
        fclose($out);
    }
    return [$exit, readJson($status) ?? []];
}

/** What he fetched while it played, newest first (his page) — only entries in their shape */
function jackLiveEntries(string $dir = JACK_DATA): array
{
    $j = readJson("$dir/" . JACK_LIVE_LOG);
    return array_values(array_filter(($j['v'] ?? null) === 1 && is_array($j['entries'] ?? null) ? $j['entries'] : [],
        fn ($e) => is_array($e) && is_int($e['time'] ?? null) && is_string($e['result'] ?? null)));
}

/** One more entry, newest first — the same refusal of the same playback again (every look while the mover works): one entry, counted */
function jackLiveRemember(array $entry, string $dir = JACK_DATA): void
{
    jackDataDir($dir);
    $old = jackLiveEntries($dir);
    $top = $old[0] ?? null;
    if (($entry['result'] ?? '') === 'refused' && is_array($top) && ($top['result'] ?? '') === 'refused'
        && array_intersect_key($top, array_flip(['rel', 'why', 'user', 'server'])) == array_intersect_key($entry, array_flip(['rel', 'why', 'user', 'server']))) {
        $entry += ['first' => (int) ($top['first'] ?? $top['time']), 'times' => (int) ($top['times'] ?? 1) + 1];
        array_shift($old);
    }
    $entries = array_slice(array_merge([$entry], $old), 0, JACK_LIVE_KEEP);
    writeAtomic("$dir/" . JACK_LIVE_LOG, jsonEncode(['v' => 1, 'entries' => $entries]), 0600, 0, 0);
}

/**
 * php agent.php job embycache live: the candidate the look handed on — refused like a run (said in his list of what he
 * fetched), else MediaCache's run fetches it under his lock; then, with `live_switch`, the switch (jackLiveSwitch()). One
 * at a time (round 2, A6): the refusals are asked INSIDE the start lock he shares with Ms. Moverelli, together with «a
 * fetch of his is at work» (another job's marker of a live process), and his marker is set before the lock is let go; at
 * the end only his own marker is removed. A refusal because something else was at work leaves the playback a candidate for
 * the next look; a fetch attempted marks it tried (A5). $o (the tests): dir, run_dir, lock (callable → handle|null), alive
 * (callable pid → bool), refuse (callable settings → ?why), fetch (callable ask → [exit, result]), switch (callable),
 * now (monotonic s), time (the wall clock for his page).
 */
function jackLiveJob(array $o = []): int
{
    $dir = $o['dir'] ?? JACK_DATA;
    $runDir = $o['run_dir'] ?? RUN_DIR;
    $ask = readJson("$runDir/" . JACK_LIVE_ASK);
    @unlink("$runDir/" . JACK_LIVE_ASK);
    $now = $o['now'] ?? jackLiveMono();
    $wall = fn (): int => $o['time'] ?? time();
    if (!jackLiveAskOk($ask) || $now - $ask['asked'] < 0 || $now - $ask['asked'] > JACK_LIVE_ASK_FRESH) {
        fwrite(STDERR, "embycache live: nothing asked\n");
        return 1;
    }
    $settings = jackReadSettings($dir);
    $live = jackLiveSettings($settings);
    if (!$live['on']) {
        return 0;
    }
    $s = $ask['session'];
    $entry = ['time' => $wall(), 'server' => $ask['server'], 'type' => $ask['type'], 'user' => $s['user'], 'title' => $s['title'], 'rel' => $ask['rel'],
              'disk' => $ask['disk'], 'bytes' => $ask['size'], 'method' => $s['method'], 'client' => $s['client'], 'device' => $s['device']];
    $lock = ($o['lock'] ?? fn () => jackMoversLock())();
    $held = ($o['held'] ?? fn (): ?string => jackLiveHolder($runDir))();
    $why = $lock === null ? 'jack_moverelli_running'
        : (jackLiveRunning($runDir, $o['alive'] ?? null) ? 'jack_running'
        // a run waits for its turn (jackLiveHold()): no new fetch before it
        : ($held !== null ? ['jack' => 'jack_running', 'moverelli' => 'jack_moverelli_running', 'backup' => 'jack_backup_next'][$held]
        : ($o['refuse'] ?? fn (?array $set): ?string => jackLiveRefusal($set, $dir))($settings)));
    $me = getmypid();
    if ($why === null) {
        @unlink("$runDir/" . JACK_LIVE_STOP);
        writeAtomic("$runDir/" . JACK_LIVE_RUN, jsonEncode(['pid' => $me, 'boot' => jackBootId(), 'since' => $now]), 0600, 0, 0);
    }
    jackMoversUnlock($lock);
    if ($why !== null) {
        jackLiveRemember($entry + ['finished' => $wall(), 'result' => 'refused', 'why' => $why], $dir);
        logLine("Jack Streamer: live — {$ask['rel']} not fetched now ($why); the next look may hand it on again");
        return 1;
    }
    try {
        // the switch as soon as the playing file is on the pool and checked — not after the rest (round 6)
        $switched = null;
        $onFirst = function () use (&$switched, $live, $dir, $ask, $settings, $o): void {
            if ($switched !== null) {
                return;
            }
            // switched off: the running playback reads the array copy to its end, the next one the pool copy
            $switched = $live['switch'] ? ($o['switch'] ?? 'jackLiveSwitch')($ask, $settings, $dir) : ['result' => 'off', 'plays' => 'array'];
        };
        [$exit, $status] = ($o['fetch'] ?? fn (array $a, callable $first): array => jackLiveFetch($a, $dir, $settings, $first, "$runDir/" . JACK_LIVE_STOP))($ask, $onFirst);
        $got = (array) ($status['live'] ?? []);
        $done = ($got['done'] ?? null) === true;
        $entry += ['finished' => $wall(), 'result' => $done ? 'fetched' : 'not_fetched'];
        if ($done) {
            // what came with it (round 6): the item's other files, the next episodes, all bytes, the set cut for room, another disk read
            foreach (['files', 'episodes', 'bytes_all'] as $k) {
                if (is_int($got[$k] ?? null) && $got[$k] > 0) {
                    $entry[$k === 'bytes_all' ? 'bytes' : $k] = $got[$k];
                }
            }
            foreach (['cut', 'other_disk'] as $k) {
                if (($got[$k] ?? null) === true) {
                    $entry[$k] = true;
                }
            }
        }
        if (!$done) {
            $entry['why'] = is_string($got['why'] ?? null) ? $got['why'] : (($status['result'] ?? '') === 'busy' ? 'busy' : 'failed');
            logLine("Jack Streamer: live — {$ask['rel']} not fetched ({$entry['why']}, exit $exit)");
        } else {
            logLine("Jack Streamer: live — fetched {$ask['rel']} for {$s['user']} onto the pool");
            jackListNote($dir);
        }
        // attempted: never again in this playback — unless something else stood in the way (a run's lock, the array stopping)
        if (!in_array($entry['why'] ?? null, ['busy', 'array', 'run_next'], true)) {
            jackLiveTriedAdd($runDir, jackLiveKey($ask['inst'], $s), $now);
        }
        if ($done) {
            $onFirst();
            $entry['switch'] = $switched;
        }
        jackLiveRemember($entry, $dir);
        return $done ? 0 : 1;
    } finally {
        if ((int) (readJson("$runDir/" . JACK_LIVE_RUN)['pid'] ?? 0) === $me) {
            @unlink("$runDir/" . JACK_LIVE_RUN);
            @unlink("$runDir/" . JACK_LIVE_STOP);
        }
    }
}

// ===================================================================== the switch: inside Unraid with gdb, or not at all

/**
 * After a gdb switch shfs is gone or /mnt/user doesn't answer (round 7): one notification at level alert through the
 * office's gate — what happened, which film, that the shares may be gone, that the owner stops and starts the array.
 * $send (the tests): (subject, text, level) → bool.
 */
function jackGdbAlarm(array $ask, array $g, ?callable $send = null): bool
{
    $lang = officeNotifyLang();
    $p = ['file' => $ask['rel'], 'server' => $ask['server'], 'what' => officeNotifyText('jack', "notify.live_shfs_gone_what.{$g['why']}", [], $lang)];
    $subject = officeNotifyText('jack', 'notify.live_shfs_gone_subject', $p, $lang);
    $text = officeNotifyText('jack', 'notify.live_shfs_gone', $p, $lang);
    logLine("Jack Streamer: live — ALERT: after gdb {$g['why']} ({$ask['rel']}); the owner must stop and start the array");
    try {
        return $send !== null ? (bool) $send($subject, $text, 'alert')
            : officeNotify($subject, $text, 'alert', '', officeNotifyLink('#/jack/runs'), 'jack', 'live_shfs_gone');
    } catch (Throwable $e) {
        logLine("Jack Streamer: live — the notification failed: {$e->getMessage()}");
        return false;
    }
}

/**
 * After a fetch that passed its size check, with `live_switch` on (round 8, the owner 2026-12-04: gdb only): every fd
 * Unraid's shfs of /mnt/user holds on the array copy moved onto the pool copy inside shfs (jackGdbSwitch()) — nothing
 * is interrupted, no connection cut, no conversion ended, for every player and every server. Not possible (gdb not
 * there or not running here, a check refused it, gdb failed): nothing else is tried — the running playback reads the
 * array copy to its end, the next one reads the pool (`plays` says which the running one reads now). Answer {result, why?,
 * fds?, moved?, ms?, shfs?, told?, plays?}:
 *   unraid      switched: shfs reads the pool copy now (plays pool)
 *   not_needed  shfs holds nothing on the array copy (the player asked anew by itself, or stopped)
 *   none        why: settings (changed meanwhile) or a refusal of jackGdbSwitch() — nothing was done (plays array)
 *   failed      why: timeout | gdb | not_moved | shfs_gone | mount_gone — after gdb ran; shfs gone or /mnt/user not
 *               answering: an alert (told). plays pool only when every fd was moved all the same
 * $o (the tests): gdb (jackGdbHost()'s stand-in), alarm (callable ask, result → bool).
 */
function jackLiveSwitch(array $ask, ?array $settings, string $dir = JACK_DATA, array $o = []): array
{
    try {
        $cfg = jackLiveConfig($dir, array_map('strval', jackRunEnv($settings)));
    } catch (Throwable) {
        return ['result' => 'none', 'why' => 'settings', 'plays' => 'array'];
    }
    $inst = $cfg['instances'][$ask['inst']] ?? null;
    if (!is_array($inst) || $inst['url'] !== $ask['url'] || $inst['type'] !== $ask['type']) {
        return ['result' => 'none', 'why' => 'settings', 'plays' => 'array'];
    }
    $onArray = jackLiveOnDisk($cfg, $ask['disk'], $ask['rel']);
    $onPool = jpJoin($cfg['cache_path'], $ask['rel']);
    $g = jackGdbSwitch($onArray, $onPool, jpNorm($cfg['cache_path']), $o['gdb'] ?? jackGdbHost());
    if ($g['result'] === 'switched') {
        logLine("Jack Streamer: live — switched inside Unraid: shfs reads the pool copy of {$ask['rel']} now ({$g['fds']} open, gdb {$g['ms']} ms)");
        return ['result' => 'unraid', 'fds' => $g['fds'], 'ms' => $g['ms'], 'plays' => 'pool'];
    }
    if ($g['result'] === 'nothing') {
        logLine("Jack Streamer: live — {$ask['rel']}: Unraid holds nothing on the array copy any more, nothing to switch");
        return ['result' => 'not_needed'];
    }
    $out = array_intersect_key($g, array_flip(['why', 'fds', 'moved', 'ms', 'shfs']));
    $all = $g['result'] === 'failed' && isset($g['moved'], $g['fds']) && $g['moved'] === $g['fds'];
    $out = ['result' => $g['result'] === 'refused' ? 'none' : 'failed'] + $out + ['plays' => $all ? 'pool' : 'array'];
    logLine("Jack Streamer: live — not switched inside Unraid ({$g['result']}: {$g['why']}" . (isset($g['moved']) ? ", {$g['moved']} of {$g['fds']} moved, shfs {$g['shfs']}" : '')
        . '); the playback ' . ($all ? 'reads the pool copy all the same' : 'reads the array copy to its end, the next one the pool'));
    // shfs gone or /mnt/user not answering after gdb: the shares may be gone for everyone — an alert, besides his page
    if (in_array($g['why'] ?? '', ['shfs_gone', 'mount_gone'], true)) {
        $out['told'] = ($o['alarm'] ?? fn (array $a, array $r): bool => jackGdbAlarm($a, $r))($ask, $g);
    }
    return $out;
}

// ===================================================================== his page

/** For his state: the three settings, a fetch at work, what he fetched (newest first), gdb's state (jack-gdb.php) */
function jackLiveState(?array $settings, string $dir = JACK_DATA): array
{
    return jackLiveSettings($settings) + ['running' => jackLiveRunning(), 'entries' => jackLiveEntries($dir), 'gdb_status' => jackGdbPage()];
}
