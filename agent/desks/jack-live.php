<?php
declare(strict_types=1);

/*
 * Jack Streamer «live» (GitHub issue #24, 2026-12-02): what plays right now from the array is fetched onto the pool, and —
 * when the user switches that on too — the running playback is made to read the pool copy, so the array disk can sleep
 * during the film. Off by default. The owner's limits: nothing that relies on RAM (page cache), no server restart; Plex +
 * transcoding is fetched but switched only inside Unraid. Round 7 (the owner's decision 2026-12-03, «Weg 2»): when gdb is
 * switched on too (`live_gdb`), the switch is done inside Unraid's shfs first (jack-gdb.php) — nothing is interrupted;
 * only when that is off, unavailable or refused the old way below runs.
 *
 * What was measured (the coordinator, test VM with real disks; Jellyfin 12.4, Emby 4.10.1, Plex 1.43.5): direct play and
 * direct stream are one HTTP request of the player = one open file on /mnt/diskN inside shfs, for as long as that request
 * lives — also after a pool copy exists and the array file is gone; every NEW request opens the pool copy. A reset of that
 * one TCP connection (kernel SOCK_DESTROY via `ss -K` in the server's network namespace) makes the player ask again from
 * where it was (Chrome, VLC, an ffmpeg player with reconnect) — or stop (an ffmpeg player without reconnect): counted per
 * player, a stop told once a day (round 5: no automatic «never again» — the owner sets a player to «don't interrupt»). Transcoding on Jellyfin/Emby: `DELETE /Videos/ActiveEncodings` ends that one ffmpeg, the next segment request
 * starts a new one on the pool copy. Plex has no such call.
 *
 * Four settings in his setup («More»): `live` (off), `live_wait` (minutes a playback must run before he fetches it, 1–30,
 * 2), `live_switch` (off), `live_gdb` (off: «switch without interruption», only with `live_switch`). The parts:
 *
 *   the look     every JACK_LIVE_EVERY s while `live` is on and none of his runs (nor a fetch) goes: his tick starts ONE
 *                child `php agent.php job jack-playing` (jackLiveLookJob()) — the servers' sessions, the candidate
 *                (jackLiveCandidates()), and for one whose wait is over the fetch job via hostLaunch()
 *   the fetch    `php agent.php job embycache live` (the plugin-update guard's pattern covers it): his run's refusals
 *                (jackRunCheck(), Unraid's mover, a backup's local part, Ms. Moverelli), then MediaCache's run in its
 *                mode `--live` (jack-run.php: the run's own copy routine for this one file, his lock, his list)
 *   the switch   only with `live_switch`, only after a fetch that passed its size check: jackLiveSwitch() — with
 *                `live_gdb` inside shfs first (jackGdbSwitch()), else / refused the old way
 *
 * Files: RAM (RUNDIR_FILES) jack-playing-seen.json (first seen per session and item), jack-playing-ask.json (the candidate
 * handed to the fetch), jack-playing-run.json (the fetch at work); his data folder live.json (what he fetched, ≤ 20),
 * live-players.json (the players he met: counts and the owner's setting), live-status.json (the fetch's result as the run wrote it).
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
const JACK_LIVE_PLAYERS    = 'live-players.json';
const JACK_LIVE_STATUS     = 'live-status.json';
const JACK_LIVE_KEEP       = 20;          // fetches kept for his page
const JACK_LIVE_PLAYERS_MAX = 100;        // players kept on his page
const JACK_LIVE_SEEN_MAX   = 50;          // sessions remembered between two looks
const JACK_LIVE_FILM_BYTES = 16 << 20;    // a connection that carried this much is a film's, never an API call's
const JACK_LIVE_AFTER      = 30;          // s after the switch before the sessions are asked once more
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

/** The four settings as they are meant: off unless a real true; the wait an int 1–30 (else the default); gdb only with the switch */
function jackLiveSettings(?array $s): array
{
    $wait = $s['live_wait'] ?? null;
    $on = ($s['live'] ?? null) === true;
    $switch = $on && ($s['live_switch'] ?? null) === true;
    return ['on' => $on, 'wait' => is_int($wait) && $wait >= 1 && $wait <= JACK_LIVE_WAIT_MAX ? $wait : JACK_LIVE_WAIT,
            'switch' => $switch, 'gdb' => $switch && ($s['live_gdb'] ?? null) === true];
}

/** jackSave()'s strict check of the four (a key missing keeps what is saved): booleans only, the wait an int 1–30 */
function jackLiveSaveCheck(array $in): void
{
    foreach (['live', 'live_switch', 'live_gdb'] as $k) {
        if (array_key_exists($k, $in) && !is_bool($in[$k])) {
            throw new Problem('bad_request');
        }
    }
    if (array_key_exists('live_wait', $in) && (!is_int($in['live_wait']) || $in['live_wait'] < 1 || $in['live_wait'] > JACK_LIVE_WAIT_MAX)) {
        throw new Problem('bad_request');
    }
}

// ===================================================================== who plays what (the servers' sessions)

/** A player's address as the servers give it («1.2.3.4», «1.2.3.4:5678», «[::ffff:1.2.3.4]:5», «::ffff:1.2.3.4»): the address alone, '' unknown */
function jackLiveAddress(mixed $v): string
{
    $a = strtolower(trim(is_string($v) ? $v : ''));
    if (preg_match('/^\[([0-9a-f:.]+)\](?::\d+)?$/D', $a, $m)) {
        $a = $m[1];
    } elseif (substr_count($a, ':') === 1) {
        $a = explode(':', $a)[0];
    }
    if (str_starts_with($a, '::ffff:') && filter_var(substr($a, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $a = substr($a, 7);
    }
    return filter_var($a, FILTER_VALIDATE_IP) !== false ? $a : '';
}

/** A short text from a server's answer (a name, a version): a string, at most $max characters, no control characters */
function jackLiveText(mixed $v, int $max = 80): string
{
    return is_scalar($v) ? mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub((string) $v, 'UTF-8'))), 0, $max) : '';
}

/**
 * One server's sessions — EVERY one (round 2, A1: an idle one, or one playing live TV without a file, counts for «one session
 * at that address» too): {id, user_id, user, item, title, path ('' when it plays no file), paused, method (direct|transcode),
 * device_id, play_session, client, version, device, address, pos, len (seconds; 0 unknown)}. The play method: Jellyfin/Emby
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
                'device_id' => jackLiveText($player['machineIdentifier'] ?? '', 128), 'play_session' => '',
                'client' => jackLiveText($player['product'] ?? ''), 'version' => jackLiveText($player['version'] ?? '', 40),
                'device' => jackLiveText(($player['title'] ?? '') ?: ($player['platform'] ?? '')), 'address' => jackLiveAddress($player['address'] ?? ''),
                'pos' => jackLiveSeconds($m['viewOffset'] ?? 0, 1000), 'len' => jackLiveSeconds($m['duration'] ?? 0, 1000),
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
            'device_id' => jackLiveText($s['DeviceId'] ?? '', 128), 'play_session' => jackLiveText($ps['PlaySessionId'] ?? ($s['PlaySessionId'] ?? ''), 128),
            'client' => jackLiveText($s['Client'] ?? ''), 'version' => jackLiveText($s['ApplicationVersion'] ?? '', 40),
            'device' => jackLiveText($s['DeviceName'] ?? ''), 'address' => jackLiveAddress($s['RemoteEndPoint'] ?? ''),
            'pos' => jackLiveSeconds($ps['PositionTicks'] ?? 0, 10_000_000), 'len' => jackLiveSeconds($item['RunTimeTicks'] ?? 0, 10_000_000),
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

/** A position or a length as the servers give it (ticks of 100 ns, milliseconds): whole seconds, 0 when unknown */
function jackLiveSeconds(mixed $v, int $per): int
{
    return (is_int($v) || is_float($v)) && $v > 0 ? (int) ($v / $per) : 0;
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
        && !array_diff(['id', 'user_id', 'user', 'item', 'title', 'path', 'method', 'device_id', 'play_session', 'client', 'version', 'device', 'address'], array_keys($s))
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
        $onFirst = function () use (&$switched, $live, $dir, $ask, $s, $settings, $wall, $o): void {
            if ($switched !== null) {
                return;
            }
            if (!$live['switch']) {
                $switched = ['result' => 'off'];
                return;
            }
            $switched = ($o['switch'] ?? 'jackLiveSwitch')($ask, $settings, $dir);
            // the player met: on his page from now on with the owner's setting (round 5) — not when it was switched inside
            // Unraid (round 7: nothing interrupted, his setting doesn't apply; the list stays for the old way)
            if (($switched['result'] ?? '') !== 'unraid') {
                jackLiveMeet($dir, $ask['type'], $s['client'], $s['method'], $wall());
            }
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

// ===================================================================== the switch: the readings (each a pure parser of what the host says)

/**
 * An address with its port as ss prints it («1.2.3.4:5», «[::ffff:1.2.3.4]:5», «[fe80::1%eth0]:5», «*:5»): [address
 * (normalised, to compare), port, the address exactly as printed (what `ss -K dst` gets back: round 2, A7)] or null
 */
function jackLiveSsAddr(string $tok): ?array
{
    if (!preg_match('/^(\[[0-9a-fA-F:.%a-z0-9]+\]|[0-9.]+|\*):(\d{1,5})$/D', $tok, $m)) {
        return null;
    }
    $a = trim($m[1], '[]');
    $a = preg_replace('/%.*$/', '', $a);
    return [$a === '*' ? '*' : jackLiveAddress($a), (int) $m[2], $m[1]];
}

/**
 * `ss -tniH state established '( sport = :PORT )'` in the server's network namespace: the established connections with
 * what each has sent — [{local, lport, peer, pport, bytes}]. Each socket is one line and (with -i) an indented line of its
 * numbers after it; a first column naming the state is passed over.
 *
 * @return list<array{local: string, lport: int, peer: string, pport: int, bytes: int}>
 */
function jackLiveConnections(string $text): array
{
    $out = [];
    $last = null;           // the socket an indented line of numbers belongs to — none after a line that didn't parse (round 4)
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^\s/', $line)) {
            if ($last !== null && preg_match('/\bbytes_sent:(\d+)/', $line, $m)) {
                $out[$last]['bytes'] = (int) $m[1];
            }
            continue;
        }
        $last = null;
        $addrs = array_values(array_filter(array_map('jackLiveSsAddr', preg_split('/\s+/', trim($line)) ?: [])));
        if (count($addrs) >= 2 && $addrs[0][0] !== '' && $addrs[1][0] !== '') {
            $last = count($out);
            $out[] = ['local' => $addrs[0][0], 'lport' => $addrs[0][1], 'peer' => $addrs[1][0], 'pport' => $addrs[1][1], 'peer_raw' => $addrs[1][2],
                      'bytes' => preg_match('/\bbytes_sent:(\d+)/', $line, $m) ? (int) $m[1] : 0];
        }
    }
    return $out;
}

/** `ss -tlnpH` in the host's namespace: who listens on which port — [{port, pids}] */
function jackLiveListeners(string $text): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        $addrs = array_values(array_filter(array_map('jackLiveSsAddr', preg_split('/\s+/', trim($line)) ?: [])));
        if (!$addrs || !preg_match_all('/pid=(\d+)/', $line, $m)) {
            continue;
        }
        $out[] = ['port' => $addrs[0][1], 'pids' => array_values(array_unique(array_map('intval', $m[1])))];
    }
    return $out;
}

/** `docker inspect` of a running container as the lookup takes it: {name, pid, ips, host (network «host»), ports: host port => container port} */
function jackLiveContainer(array $inspect): ?array
{
    $pid = $inspect['State']['Pid'] ?? null;
    if (!is_int($pid) || $pid <= 1 || ($inspect['State']['Running'] ?? false) !== true) {
        return null;
    }
    $ips = [];
    foreach ((array) ($inspect['NetworkSettings']['Networks'] ?? []) as $net) {
        foreach (['IPAddress', 'GlobalIPv6Address'] as $k) {
            if (is_array($net) && ($a = jackLiveAddress($net[$k] ?? '')) !== '') {
                $ips[] = $a;
            }
        }
    }
    $ports = [];
    foreach ((array) ($inspect['HostConfig']['PortBindings'] ?? []) as $inner => $binds) {
        if (preg_match('#^(\d{1,5})/tcp$#D', (string) $inner, $m)) {
            foreach ((array) $binds as $b) {
                if (is_array($b) && preg_match('/^\d{1,5}$/D', (string) ($b['HostPort'] ?? ''))) {
                    // the address it is published on (round 4): '' any (empty, 0.0.0.0, ::)
                    $ip = jackLiveAddress($b['HostIp'] ?? '');
                    $ports[] = ['host' => (int) $b['HostPort'], 'ip' => in_array($ip, ['0.0.0.0', '::'], true) ? '' : $ip, 'inner' => (int) $m[1]];
                }
            }
        }
    }
    return ['name' => (string) ($inspect['Name'] ?? ''), 'pid' => $pid, 'ips' => $ips, 'host' => ($inspect['HostConfig']['NetworkMode'] ?? '') === 'host', 'ports' => $ports];
}

/**
 * Where the media server of $url listens, only when it runs on THIS server: {pid (whose network namespace), port (the
 * server's port in it)} — a container at its own address (its port as the URL says), a container that publishes the URL's
 * port on one of the host's addresses (the container's port), or a process in the host's namespace listening on that port
 * (a container on the host's network, or no container). Else {why}: not_local (another machine, a reverse proxy's name),
 * no_process (nothing found listening there).
 */
function jackLiveServerNet(string $url, array $containers, array $addrs, array $listeners): array
{
    $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    $port = (int) (parse_url($url, PHP_URL_PORT) ?: (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80));
    $ip = jackLiveAddress($host);
    foreach ($containers as $c) {
        if ($ip !== '' && in_array($ip, $c['ips'], true)) {
            return ['pid' => $c['pid'], 'port' => $port, 'container' => $c['name']];
        }
    }
    if (!in_array($host, $addrs, true) && !in_array($ip, $addrs, true)) {
        return ['why' => 'not_local'];
    }
    foreach ($containers as $c) {
        foreach ($c['host'] ? [] : $c['ports'] as $b) {
            // published on that port — on every address, or exactly on the one the setup names (round 4)
            if ($b['host'] === $port && ($b['ip'] === '' || $b['ip'] === $ip || $b['ip'] === $host)) {
                return ['pid' => $c['pid'], 'port' => $b['inner'], 'container' => $c['name']];
            }
        }
    }
    foreach ($listeners as $l) {
        if ($l['port'] === $port && $l['pids']) {
            return ['pid' => $l['pids'][0], 'port' => $port];
        }
    }
    return ['why' => 'no_process'];
}

/**
 * Is the process listening there the media server itself (round 2, A2) — never a reverse proxy that publishes the same
 * address: its comm or the name of the program it runs (Jellyfin: jellyfin; Emby: EmbyServer; Plex: Plex Media Server)
 */
function jackLiveIsServer(string $type, string $comm, string $cmdline): bool
{
    $prog = basename(explode("\0", $cmdline)[0] ?? '');
    $pattern = ['jellyfin' => '/^jellyfin$/i', 'emby' => '/^(EmbyServer|emby-server|embyserver)$/i', 'plex' => '/^Plex Media Serv(er)?$/'][$type] ?? '/^$/';
    return (bool) preg_match($pattern, trim($comm)) || (bool) preg_match($pattern, $prog)
        || ($type === 'emby' && (bool) preg_match('#/EmbyServer\.dll(\s|$)#', str_replace("\0", ' ', $cmdline)))
        || ($type === 'jellyfin' && (bool) preg_match('#/jellyfin(\.dll)?(\s|$)#', str_replace("\0", ' ', $cmdline)));
}

/**
 * The players he met (round 5, the owner 2026-12-02: no automatic «never again» — he tells, the owner decides): key
 * «type|client|method» => {type, client, method, at (last seen, wall clock), last: back|stopped|'' (what happened the last
 * time he interrupted it), back, stops (how often it came back / stopped), leave (the OWNER's setting «don't interrupt»;
 * only his click changes it), told (the day, Y-m-d, he last told about it), day (Y-m-d) and day_stops (its stops that day)}.
 * Read tolerant: an entry of round 2–4 ({result: fine|once|failed, fails}) becomes its counts — never «leave»: that only the
 * owner sets.
 */
function jackLivePlayers(string $dir = JACK_DATA): array
{
    $j = readJson("$dir/" . JACK_LIVE_PLAYERS);
    $out = [];
    foreach (($j['v'] ?? null) === 1 && is_array($j['players'] ?? null) ? $j['players'] : [] as $key => $p) {
        if (!is_array($p) || !is_int($p['at'] ?? null) || !is_string($p['type'] ?? null) || !is_string($p['client'] ?? null) || !is_string($p['method'] ?? null)) {
            continue;
        }
        $old = $p['result'] ?? null;
        $last = in_array($p['last'] ?? null, ['back', 'stopped'], true) ? $p['last'] : match ($old) { 'fine' => 'back', 'once', 'failed' => 'stopped', default => '' };
        $out[(string) $key] = ['type' => $p['type'], 'client' => $p['client'], 'method' => $p['method'], 'at' => $p['at'], 'last' => $last,
            'back' => is_int($p['back'] ?? null) ? max(0, $p['back']) : ($old === 'fine' ? 1 : 0),
            'stops' => is_int($p['stops'] ?? null) ? max(0, $p['stops']) : (in_array($old, ['once', 'failed'], true) ? max(1, (int) ($p['fails'] ?? 1)) : 0),
            'leave' => ($p['leave'] ?? null) === true,
            'told' => is_string($p['told'] ?? null) ? $p['told'] : '', 'day' => is_string($p['day'] ?? null) ? $p['day'] : '',
            'day_stops' => is_int($p['day_stops'] ?? null) ? max(0, $p['day_stops']) : 0];
    }
    return $out;
}

function jackLivePlayerKey(string $type, string $client, string $method): string
{
    return "$type|$client|$method";
}

/** The players written back (newest JACK_LIVE_PLAYERS_MAX kept; those the owner set to «don't interrupt» first) */
function jackLivePlayersWrite(string $dir, array $all): void
{
    if (count($all) > JACK_LIVE_PLAYERS_MAX) {
        uasort($all, fn (array $a, array $b): int => [$b['leave'], $b['at']] <=> [$a['leave'], $a['at']]);
        $all = array_slice($all, 0, JACK_LIVE_PLAYERS_MAX, true);
    }
    jackDataDir($dir);
    writeAtomic("$dir/" . JACK_LIVE_PLAYERS, jsonEncode(['v' => 1, 'players' => (object) $all]), 0600, 0, 0);
}

/** A player met (a fetch of its playback with the switch on): on his page from now on, so the owner can set it — nothing counted */
function jackLiveMeet(string $dir, string $type, string $client, string $method, int $now): void
{
    $all = jackLivePlayers($dir);
    $key = jackLivePlayerKey($type, $client, $method);
    $all[$key] = ($all[$key] ?? ['type' => $type, 'client' => $client, 'method' => $method, 'last' => '', 'back' => 0, 'stops' => 0, 'leave' => false,
                                 'told' => '', 'day' => '', 'day_stops' => 0]) + [];
    $all[$key]['at'] = $now;
    jackLivePlayersWrite($dir, $all);
}

/**
 * What happened when he interrupted a player (round 5): it came back — counted; it did not — counted, and told once a day
 * (the first stop of a day: `tell` true, the day noted; further stops that day only counted). He keeps switching it either
 * way — only the owner's «don't interrupt» stops that. Answer: {stops, tell}.
 */
function jackLiveLearn(string $dir, string $type, string $client, string $method, bool $back, int $now): array
{
    $all = jackLivePlayers($dir);
    $key = jackLivePlayerKey($type, $client, $method);
    $p = $all[$key] ?? ['type' => $type, 'client' => $client, 'method' => $method, 'last' => '', 'back' => 0, 'stops' => 0, 'leave' => false,
                        'told' => '', 'day' => '', 'day_stops' => 0];
    $day = date('Y-m-d', $now);
    $tell = false;
    if ($back) {
        $p['back']++;
        $p['last'] = 'back';
    } else {
        $p['stops']++;
        $p['last'] = 'stopped';
        $p['day_stops'] = $p['day'] === $day ? $p['day_stops'] + 1 : 1;
        $p['day'] = $day;
        if ($p['told'] !== $day) {
            $p['told'] = $day;
            $tell = true;
        }
    }
    $p['at'] = $now;
    $all[$key] = $p;
    jackLivePlayersWrite($dir, $all);
    return ['stops' => $p['stops'], 'tell' => $tell];
}

/** Action live_player: the owner's setting for one player — «switch» (the default) or «leave» (never interrupted) */
function jackLivePlayerSet(string $key, string $mode, string $dir = JACK_DATA): array
{
    if (!in_array($mode, ['switch', 'leave'], true)) {
        throw new Problem('bad_request');
    }
    $all = jackLivePlayers($dir);
    if (!isset($all[$key])) {
        throw new Problem('unknown_target', ['target' => mb_substr($key, 0, 80)]);
    }
    $all[$key]['leave'] = $mode === 'leave';
    jackLivePlayersWrite($dir, $all);
    logLine("Jack Streamer: live — the player $key set to «" . ($mode === 'leave' ? "don't interrupt" : 'switch') . '» on his page');
    return ['ok' => true, 'state' => jackScan()];
}

/** Action live_forget: one player taken off his list (met again, it comes back with the default «switch») */
function jackLiveForget(string $key, string $dir = JACK_DATA): array
{
    $all = jackLivePlayers($dir);
    if (!isset($all[$key])) {
        throw new Problem('unknown_target', ['target' => mb_substr($key, 0, 80)]);
    }
    unset($all[$key]);
    jackLivePlayersWrite($dir, $all);
    logLine("Jack Streamer: live — the player $key taken off his list");
    return ['ok' => true, 'state' => jackScan()];
}

/**
 * The notification when a player did not come back (round 5): the office's one path (officeNotify(), the Team Lead's gate,
 * mail when the owner set it up), warning, event live_not_back — which player (name, server, way of playing), whose
 * playback, which film, when, and where to change it. $send (the tests): the call instead of officeNotify().
 */
function jackLiveTell(array $ask, array $s, int $time, ?callable $send = null): bool
{
    $lang = officeNotifyLang();
    $p = ['player' => $s['client'] !== '' ? $s['client'] : officeNotifyText('jack', 'live.client_unknown', [], $lang),
          'device' => $s['device'] !== '' ? $s['device'] : '-', 'server' => $ask['server'], 'user' => $s['user'] !== '' ? $s['user'] : '-',
          'title' => $s['title'] !== '' ? $s['title'] : $ask['rel'], 'time' => date('H:i', $time),
          'method' => officeNotifyText('jack', "live.method.{$s['method']}", [], $lang)];
    $subject = officeNotifyText('jack', 'notify.live_not_back_subject', $p, $lang);
    $text = officeNotifyText('jack', 'notify.live_not_back', $p, $lang);
    try {
        return $send !== null ? (bool) $send($subject, $text)
            : officeNotify($subject, $text, 'warning', '', officeNotifyLink('#/jack/runs'), 'jack', 'live_not_back');
    } catch (Throwable $e) {
        logLine("Jack Streamer: live — the notification failed: {$e->getMessage()}");
        return false;
    }
}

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

// ===================================================================== the switch: the decision

/** The playback asked for among a server's sessions: the same session and item — or (Plex makes a new session for a new request) the same player and item */
function jackLiveFind(array $ask, ?array $sessions): ?array
{
    $a = $ask['session'];
    foreach ($sessions ?? [] as $x) {
        if ($x['item'] === $a['item'] && ($x['id'] === $a['id'] || ($a['device_id'] !== '' && $x['device_id'] === $a['device_id']))) {
            return $x;
        }
    }
    return null;
}

/**
 * What to do with the playback just fetched, pure. $ask: the look's candidate; $now: the server's sessions now — every one,
 * also those playing no file (null: no answer); $learnt: jackLivePlayers(); $net: where the media server's own process is
 * (jackLiveServerChecked(): the listener in its namespace verified by name); $conns: jackLiveConnections() in its namespace.
 * Answer {do: convert|reset|none, why?, session?, conn?, pid?, port?}:
 *   gone / no_answer  the playback is no longer there / the server didn't answer
 *   leave             the OWNER set this player (server type + client + play method) to «don't interrupt» on the page
 *   converting        Jellyfin/Emby: end the server's own converter of this film (jackLiveConverters(); round 3, measured:
 *                     the server starts it again from the pool copy when the player reaches the seam); Plex: none
 *                     (plex_transcode — ending its transcoder ends the whole session)
 *   direct            only with the server's own process found on this machine (net's why), exactly ONE session of that
 *                     server at the player's address — any session, idle or playing no file too (shared_address; none
 *                     known: no_address) — and exactly ONE connection from that address to the server's port that carried a
 *                     film's bytes (none: no_connection; two or more: two_connections)
 */
function jackLiveSwitchDecide(array $ask, ?array $now, array $learnt, ?array $net, array $conns): array
{
    $s = jackLiveFind($ask, $now);
    if ($s === null) {
        return ['do' => 'none', 'why' => $now === null ? 'no_answer' : 'gone'];
    }
    // only the owner's setting stops it (round 5) — never something he learnt by himself
    if (($learnt[jackLivePlayerKey($ask['type'], $s['client'], $s['method'])]['leave'] ?? null) === true) {
        return ['do' => 'none', 'why' => 'leave'];
    }
    if ($s['method'] === 'transcode' && $ask['type'] === 'plex') {
        return ['do' => 'none', 'why' => 'plex_transcode'];
    }
    if ($net === null || isset($net['why'])) {
        return ['do' => 'none', 'why' => $net['why'] ?? 'no_process'];
    }
    if ($s['method'] === 'transcode') {
        return ['do' => 'convert', 'session' => $s, 'pid' => $net['pid']];
    }
    if ($s['address'] === '') {
        return ['do' => 'none', 'why' => 'no_address'];
    }
    if (count(array_filter($now, fn (array $x): bool => $x['address'] === $s['address'])) !== 1) {
        return ['do' => 'none', 'why' => 'shared_address'];
    }
    $film = array_values(array_filter($conns, fn (array $c): bool => $c['peer'] === $s['address'] && $c['lport'] === $net['port'] && $c['bytes'] >= JACK_LIVE_FILM_BYTES));
    if (count($film) !== 1) {
        return ['do' => 'none', 'why' => $film ? 'two_connections' : 'no_connection'];
    }
    return ['do' => 'reset', 'session' => $s, 'conn' => $film[0], 'pid' => $net['pid'], 'port' => $net['port']];
}

// ===================================================================== the converter (round 3)

/**
 * The media server's converters of one film, pure. $procs: pid => {ppid, exe (/proc/<pid>/exe, as the process sees it),
 * fds (its open files' links), args (its command line)}; $server: the server's own process (verified by name as the
 * listener in its namespace); $path: the film as the server sees it (the session's path). A converter: a child of exactly
 * that process, its program called exactly «ffmpeg» (Jellyfin's /usr/lib/jellyfin-ffmpeg/ffmpeg, Emby's /bin/ffmpeg —
 * seen on the test VM 2026-12-02), and this film open (a whole path, never a part of one). @return list<int>
 */
function jackLiveConverters(array $procs, int $server, string $path): array
{
    $out = [];
    foreach ($procs as $pid => $p) {
        if (($p['ppid'] ?? 0) === $server && basename((string) ($p['exe'] ?? '')) === 'ffmpeg' && in_array($path, (array) ($p['fds'] ?? []), true)) {
            $out[] = (int) $pid;
        }
    }
    sort($out);
    return $out;
}

/**
 * Where a converter writes its segments, from its command line: Jellyfin's `-hls_segment_filename <pattern>`, Emby's
 * segment muxer (`-f segment`, the pattern its last argument). Neither (a progressive conversion, not HLS): null — such a
 * one is never ended. Whether a pattern is safe to tidy after is jackLiveSegSafe()'s.
 */
function jackLiveSegPattern(array $args): ?string
{
    $pattern = null;
    $i = array_search('-hls_segment_filename', $args, true);
    if ($i !== false && isset($args[$i + 1])) {
        $pattern = (string) $args[$i + 1];
    } else {
        foreach ($args as $n => $a) {
            if ($a === '-f' && ($args[$n + 1] ?? null) === 'segment') {
                $pattern = (string) end($args);
                break;
            }
        }
    }
    return $pattern;
}

/** A segment pattern safe to look for its last file: absolute, exactly one «%d» in its file name, no other «%», no «..» */
function jackLiveSegSafe(string $pattern): bool
{
    return str_starts_with($pattern, '/') && substr_count($pattern, '%') === 1 && substr_count(basename($pattern), '%d') === 1
        && !in_array('..', explode('/', $pattern), true) && !str_contains($pattern, "\0");
}

/**
 * The converter's unfinished segment, pure (round 4: never «the highest number» — after a seek back Jellyfin keeps older,
 * higher-numbered finished segments): of the files the converter has open, those in the pattern's folder whose name is
 * exactly <prefix><digits><suffix>. A pattern that isn't safe (jackLiveSegSafe()): none. @return list<string>
 */
function jackLiveSegOpen(string $pattern, array $fds): array
{
    if (!jackLiveSegSafe($pattern)) {
        return [];
    }
    [$prefix, $suffix] = explode('%d', basename($pattern), 2);
    $re = '/^' . preg_quote($prefix, '/') . '\d{1,9}' . preg_quote($suffix, '/') . '$/D';
    return array_values(array_unique(array_filter($fds, fn ($f): bool => is_string($f) && dirname($f) === dirname($pattern) && preg_match($re, basename($f)) === 1)));
}

/**
 * The converter switch (round 3, round 4): the server's converters of this film (jackLiveConverters()) — none: nothing (the
 * conversion is done, e.g. a re-pack); more than one (two people converting the same film): nothing — the other viewer's
 * player was never asked (two_conversions). The one: its segment pattern read (none: not_hls) and the segment it has open
 * noted; right before the signal its stat read again — the same start time, the same parent, still «ffmpeg», else the pid
 * may be another process by now: converter_gone, nothing signalled. SIGTERM to exactly that pid (never a pattern or a group), waited up
 * to 5 s (still there: not_ended, never SIGKILL). Then, Jellyfin's HLS muxer only, the segment it had open removed inside the
 * server's own mount namespace (`nsenter -m rm`) — unless a live child of the server carries the same pattern already (it
 * restarted the conversion meanwhile: restarted) or none was open (none); Emby's segment muxer: kept (one removed is 404 for
 * good there). Answer {ok, why?, ended, tidy: removed|kept|none|restarted|failed}.
 */
function jackLiveEndConverters(array $h, int $server, string $path): array
{
    $procs = ($h['children'])($server);
    $pids = jackLiveConverters($procs, $server, $path);
    if (!$pids) {
        return ['ok' => false, 'why' => 'no_converter', 'ended' => 0];
    }
    if (count($pids) > 1) {
        return ['ok' => false, 'why' => 'two_conversions', 'ended' => 0];
    }
    $pid = $pids[0];
    $p = $procs[$pid];
    $args = (array) ($p['args'] ?? []);
    $pattern = jackLiveSegPattern($args);
    if ($pattern === null) {
        return ['ok' => false, 'why' => 'not_hls', 'ended' => 0];
    }
    $hls = in_array('-hls_segment_filename', $args, true);
    $open = $hls ? jackLiveSegOpen($pattern, (array) ($p['fds'] ?? [])) : [];
    $now = ($h['stat'])($pid);
    if ($now === null || ($now['start'] ?? null) !== ($p['start'] ?? null) || ($now['ppid'] ?? null) !== $server || basename((string) ($now['exe'] ?? '')) !== 'ffmpeg') {
        return ['ok' => false, 'why' => 'converter_gone', 'ended' => 0];
    }
    ($h['term'])($pid);
    for ($i = 0; $i < 50 && ($h['alive'])($pid); $i++) {
        ($h['nap'])(100);
    }
    if (($h['alive'])($pid)) {
        return ['ok' => false, 'why' => 'not_ended', 'ended' => 0];
    }
    if (!$hls) {
        return ['ok' => true, 'ended' => 1, 'tidy' => 'kept'];
    }
    if (!$open) {
        return ['ok' => true, 'ended' => 1, 'tidy' => 'none'];
    }
    foreach (($h['children'])($server) as $cpid => $c) {
        if ($cpid !== $pid && ($h['alive'])((int) $cpid) && in_array($pattern, (array) ($c['args'] ?? []), true)) {
            return ['ok' => true, 'ended' => 1, 'tidy' => 'restarted'];
        }
    }
    $done = true;
    foreach ($open as $f) {
        $done = ($h['unlink'])($server, $f) && $done;
    }
    return ['ok' => true, 'ended' => 1, 'tidy' => $done ? 'removed' : 'failed'];
}

// ===================================================================== the switch: doing it

/** shfs's open files, a link of a file already deleted (the fetch unlinked the array copy) without its « (deleted)» (A3) */
function jackLiveOpen(array $h): array
{
    return array_map(fn (string $l): string => (string) preg_replace('/ \(deleted\)$/D', '', $l), ($h['open'])());
}

/**
 * Where the media server listens, checked: jackLiveServerNet() finds a namespace, then the process that listens on that port
 * IN it must be the media server (A2) — else {why: not_server} (the address in the setup leads to something else first, a
 * reverse proxy). Answer as jackLiveServerNet(), the pid the listener's own.
 */
function jackLiveServerChecked(string $type, string $url, array $h): array
{
    $net = jackLiveServerNet($url, ($h['containers'])(), ($h['addrs'])(), jackLiveListeners(($h['listeners'])()));
    if (!isset($net['pid'])) {
        return $net;
    }
    foreach (jackLiveListeners(($h['ns_listeners'])($net['pid'])) as $l) {
        if ($l['port'] !== $net['port']) {
            continue;
        }
        foreach ($l['pids'] as $pid) {
            [$comm, $cmdline] = ($h['proc'])($pid);
            if (jackLiveIsServer($type, $comm, $cmdline)) {
                return ['pid' => $pid, 'port' => $net['port']] + array_intersect_key($net, ['container' => 1]);
            }
        }
    }
    return ['why' => 'not_server'];
}

/**
 * After a fetch that passed its size check (live_switch on): is the array copy still open (shfs's open files, read only;
 * after the fetch the link reads « (deleted)»)? No — the player asked anew by itself or stopped: nothing to do. Yes — the
 * decision (jackLiveSwitchDecide()); direct: the reset of the film's connection (counted only when the connection is gone at
 * a look right after: `ss -K` ends 0 also when nothing matched); converting (Jellyfin, Emby): the server's own converter of
 * this film ended (jackLiveEndConverters()) — none found while the array copy is no longer open: finished. Then after
 * JACK_LIVE_AFTER s the sessions once more and shfs's open files: the same playback there and the array copy no longer
 * open (direct: the pool copy open) → switched (counted: came back); the playback gone → not_back (counted: a stop, told
 * once a day per player — jackLiveLearn(), jackLiveTell()) — unless it stood in the last 5 % of the film (ended: nothing
 * counted); the array copy still open → still_open; no answer, or (direct) neither copy open → unclear (nothing counted).
 * $h: jackLiveHost() (the tests: its own closures over stand-in command output and /proc). Answer: {result, why?, how?,
 * stops?, told?, ended?, tidy?}
 */
function jackLiveSwitch(array $ask, ?array $settings, string $dir = JACK_DATA, ?array $h = null, ?int $now = null): array
{
    $h ??= jackLiveHost();
    try {
        $cfg = jackLiveConfig($dir, array_map('strval', jackRunEnv($settings)));
    } catch (Throwable) {
        return ['result' => 'none', 'why' => 'settings'];
    }
    $inst = $cfg['instances'][$ask['inst']] ?? null;
    if (!is_array($inst) || $inst['url'] !== $ask['url'] || $inst['type'] !== $ask['type']) {
        return ['result' => 'none', 'why' => 'settings'];
    }
    $onArray = jackLiveOnDisk($cfg, $ask['disk'], $ask['rel']);
    $onPool = jpJoin($cfg['cache_path'], $ask['rel']);
    // round 7: inside Unraid first (jack-gdb.php) — switched: nothing else (no connection cut, no conversion ended); not
    // possible or refused: why, then the old way for this playback; nothing of shfs on the array copy: the old way says so
    $gdb = null;
    if (jackLiveSettings($settings)['gdb']) {
        $g = jackGdbSwitch($onArray, $onPool, jpNorm($cfg['cache_path']), $h['gdb'] ?? jackGdbHost());
        if ($g['result'] === 'switched') {
            logLine("Jack Streamer: live — switched inside Unraid: shfs reads the pool copy of {$ask['rel']} now ({$g['fds']} open, gdb {$g['ms']} ms)");
            return ['result' => 'unraid', 'fds' => $g['fds'], 'ms' => $g['ms']];
        }
        if ($g['result'] !== 'nothing') {
            $gdb = array_intersect_key($g, array_flip(['result', 'why', 'fds', 'moved', 'ms', 'shfs']));
            logLine("Jack Streamer: live — not switched inside Unraid ({$g['result']}: {$g['why']}" . (isset($g['moved']) ? ", {$g['moved']} of {$g['fds']} moved, shfs {$g['shfs']}" : '')
                . '); the old way for this playback');
            // shfs gone or /mnt/user not answering after gdb: the shares may be gone for everyone — an alert, besides his page
            if (in_array($g['why'] ?? '', ['shfs_gone', 'mount_gone'], true)) {
                $gdb['told'] = ($h['alarm'] ?? fn (array $a, array $r): bool => jackGdbAlarm($a, $r))($ask, $g);
            }
        }
    }
    $out = jackLiveSwitchOld($ask, $dir, $h, $now, $cfg, $inst, $onArray, $onPool);
    return $gdb !== null ? $out + ['gdb' => $gdb] : $out;
}

/** The old way (rounds 1–6): the player's connection cut, or Jellyfin's/Emby's conversion ended — jackLiveSwitch()'s rest */
function jackLiveSwitchOld(array $ask, string $dir, array $h, ?int $now, array $cfg, array $inst, string $onArray, string $onPool): array
{
    if (!in_array($onArray, jackLiveOpen($h), true)) {
        return ['result' => 'not_needed'];
    }
    $sessions = ($h['sessions'])($inst, $cfg);
    $before = jackLiveFind($ask, $sessions);
    $net = null;
    $conns = [];
    $method = $before['method'] ?? '';
    if ($method === 'direct' || ($method === 'transcode' && $ask['type'] !== 'plex')) {
        $missing = ($h['tools'])();
        if ($missing) {
            return ['result' => 'none', 'why' => 'tools', 'missing' => implode(', ', $missing)];
        }
        $net = jackLiveServerChecked($ask['type'], $ask['url'], $h);
        $conns = isset($net['pid']) && $method === 'direct' ? jackLiveConnections(($h['conns'])($net['pid'], $net['port'])) : [];
    }
    $d = jackLiveSwitchDecide($ask, $sessions, jackLivePlayers($dir), $net, $conns);
    if ($d['do'] === 'none') {
        return ['result' => 'none', 'why' => $d['why']];
    }
    $s = $d['session'];
    $extra = [];
    if ($d['do'] === 'convert') {
        $e = jackLiveEndConverters($h, $d['pid'], $s['path']);
        if (!$e['ok']) {
            if ($e['why'] === 'no_converter' && !in_array($onArray, jackLiveOpen($h), true)) {
                return ['result' => 'finished', 'how' => 'convert'];
            }
            return ['result' => 'none', 'why' => $e['why'], 'how' => 'convert'];
        }
        $extra = ['ended' => 1, 'tidy' => $e['tidy']];
    } else {
        $c = $d['conn'];
        ($h['reset'])($d['pid'], $c['peer_raw'], $c['pport'], $d['port']);
        if (array_filter(jackLiveConnections(($h['conns'])($d['pid'], $d['port'])), fn (array $x): bool => $x['peer'] === $c['peer'] && $x['pport'] === $c['pport'])) {
            return ['result' => 'none', 'why' => 'reset_failed', 'how' => 'reset'];
        }
    }
    logLine('Jack Streamer: live — ' . ($d['do'] === 'convert' ? "ended the media server's conversion of the film (its last piece: {$extra['tidy']})" : 'reset the connection')
        . " of {$s['user']}'s playback ({$s['client']}) to switch it to the pool copy");
    ($h['sleep'])(JACK_LIVE_AFTER);
    $after = ($h['sessions'])($inst, $cfg);
    $open = jackLiveOpen($h);
    $back = jackLiveFind($ask, $after) !== null;
    $ended = $s['len'] > 0 && $s['pos'] >= $s['len'] * 0.95;
    $result = match (true) {
        $after === null                 => 'unclear',
        !$back && $ended                => 'ended',
        !$back                          => 'not_back',
        in_array($onArray, $open, true) => 'still_open',
        // converting: the new converter starts only when the player reaches the seam — the array copy closed is the proof
        $d['do'] === 'convert' || in_array($onPool, $open, true) => 'switched',
        default                         => 'unclear',
    };
    $out = ['result' => $result, 'how' => $d['do']] + $extra;
    // a conversion never counts «came back» (round 4: the seam may be minutes away, nothing proves the restart yet); a
    // playback gone at the re-look is a stop all the same — told once a day per player (round 5), he goes on switching it
    if ($result === 'not_back' || ($result === 'switched' && $d['do'] === 'reset')) {
        $l = jackLiveLearn($dir, $ask['type'], $s['client'], $s['method'], $result === 'switched', $now ?? time());
        $out['stops'] = $l['stops'];
        if ($l['tell']) {
            $out['told'] = ($h['tell'])($ask, $s, $now ?? time());
        }
    }
    logLine("Jack Streamer: live — the switch of {$s['user']}'s playback: $result");
    return $out;
}

/**
 * The host's readings and doings for the switch: shfs's open files (read only), the sessions, Docker, ss, nsenter, the
 * server's children (/proc), SIGTERM to one pid. $o (the tests): run (the command runner, run()'s answer), proc (the /proc
 * folder), mnt, names, inspects (callable → docker inspect answers), sessions, tools, term, alive, nap, sleep.
 */
function jackLiveHost(array $o = []): array
{
    $run = $o['run'] ?? 'run';
    $proc = $o['proc'] ?? '/proc';
    $out = fn (array $cmd): string => (string) ($run($cmd, 10)[1] ?? '');
    return [
        // every open file of every shfs process (the user share's), as /proc shows them: read only — never attached to, never signalled
        'open' => function () use ($proc, $o): array {
            $out = [];
            foreach (glob("$proc/[0-9]*/comm", GLOB_NOSORT) ?: [] as $comm) {
                if (trim((string) @file_get_contents($comm, false, null, 0, 32)) !== 'shfs') {
                    continue;
                }
                $fd = dirname($comm) . '/fd';
                foreach (@scandir($fd) ?: [] as $n) {
                    $l = ctype_digit($n) ? @readlink("$fd/$n") : false;
                    if (is_string($l) && str_starts_with($l, $o['mnt'] ?? '/mnt/')) {
                        $out[] = $l;
                    }
                }
            }
            return $out;
        },
        'proc' => fn (int $pid): array => [trim((string) @file_get_contents("$proc/$pid/comm", false, null, 0, 64)),
            (string) @file_get_contents("$proc/$pid/cmdline", false, null, 0, 4096)],
        // the server's children (round 3): parent, program, open files, command line — read only
        'children' => function (int $server) use ($proc): array {
            $out = [];
            foreach (glob("$proc/[0-9]*/stat", GLOB_NOSORT) ?: [] as $stat) {
                $st = (string) @file_get_contents($stat, false, null, 0, 1024);
                // «pid (comm) state ppid …» — the comm may hold spaces and brackets: the fields after its last «)»
                $rest = preg_split('/\s+/', trim(substr($st, (int) strrpos($st, ')') + 1))) ?: [];
                if ((int) ($rest[1] ?? 0) !== $server) {
                    continue;
                }
                $d = dirname($stat);
                $fds = [];
                foreach (@scandir("$d/fd") ?: [] as $n) {
                    $l = ctype_digit($n) ? @readlink("$d/fd/$n") : false;
                    if (is_string($l)) {
                        $fds[] = $l;
                    }
                }
                $out[(int) basename($d)] = ['ppid' => $server, 'start' => (string) ($rest[19] ?? ''), 'exe' => (string) @readlink("$d/exe"), 'fds' => $fds,
                    'args' => explode("\0", rtrim((string) @file_get_contents("$d/cmdline", false, null, 0, 65536), "\0"))];
            }
            return $out;
        },
        // the process as it is right now (round 4: the same start time, parent and program right before the signal)
        'stat' => function (int $pid) use ($proc): ?array {
            $st = @file_get_contents("$proc/$pid/stat", false, null, 0, 1024);
            if (!is_string($st)) {
                return null;
            }
            $rest = preg_split('/\s+/', trim(substr($st, (int) strrpos($st, ')') + 1))) ?: [];
            return ['ppid' => (int) ($rest[1] ?? 0), 'start' => (string) ($rest[19] ?? ''), 'state' => (string) ($rest[0] ?? ''), 'exe' => (string) @readlink("$proc/$pid/exe")];
        },
        // a segment removed inside the server's own mount namespace (round 4: never through /proc/<pid>/root from the host —
        // a symlink there could lead elsewhere); a regular file only (looked at first), its path as the server sees it
        'unlink' => $o['unlink'] ?? function (int $server, string $file) use ($run, $proc): bool {
            $f = "$proc/$server/root$file";
            if (is_link($f) || !is_file($f)) {
                return false;
            }
            return $run(['nsenter', '-t', (string) $server, '-m', '--', 'rm', '-f', '--', $file], 10)[0] === 0;
        },
        'term' => $o['term'] ?? fn (int $pid): bool => posix_kill($pid, 15),          // SIGTERM (15: the constant needs pcntl)
        // gone, or a zombie its server has not reaped yet (state Z after its last «)»: it holds no file any more — seen on the VM)
        'alive' => $o['alive'] ?? function (int $pid) use ($proc): bool {
            $st = @file_get_contents("$proc/$pid/stat", false, null, 0, 1024);
            return is_string($st) && !in_array(substr(trim(substr($st, (int) strrpos($st, ')') + 1)), 0, 1), ['Z', 'X'], true);
        },
        'nap' => $o['nap'] ?? function (int $ms): void {
            usleep($ms * 1000);
        },
        'sessions' => $o['sessions'] ?? fn (array $inst, array $cfg): ?array => jackLiveAsk($inst, $cfg, new JackPlanLive()),
        'tools' => $o['tools'] ?? fn (): array => array_values(array_filter(['nsenter', 'ss'], fn (string $t): bool => !array_filter(['/usr/bin', '/bin', '/usr/sbin', '/sbin'],
            fn (string $d): bool => is_executable("$d/$t")))),
        'containers' => function () use ($o): array {
            $out = [];
            $inspects = isset($o['inspects']) ? ($o['inspects'])() : array_map(fn (array $c): array => houseInspect($c['name']) ?? [], array_filter(houseContainers(), fn ($c) => !empty($c['running'])));
            foreach ($inspects as $i) {
                if (($c = jackLiveContainer($i)) !== null) {
                    $out[] = $c;
                }
            }
            return $out;
        },
        'addrs' => function () use ($out, $o): array {
            preg_match_all('#\binet6?\s+([0-9a-fA-F:.]+)/#', $out(['ip', '-o', 'addr', 'show']), $m);
            return array_values(array_unique(array_merge(['127.0.0.1', '::1', 'localhost'], $o['names'] ?? [strtolower((string) gethostname()), strtolower(jackHostIp())],
                array_map('jackLiveAddress', $m[1]))));
        },
        'listeners' => fn (): string => $out(['ss', '-tlnpH']),
        // the listener in the server's namespace with its own pid (A2: the process that listens there must be the server)
        'ns_listeners' => fn (int $pid): string => $out(['nsenter', '-t', (string) $pid, '-n', 'ss', '-tlnpH']),
        'conns' => fn (int $pid, int $port): string => $out(['nsenter', '-t', (string) $pid, '-n', 'ss', '-tniH', 'state', 'established', "( sport = :$port )"]),
        // the kernel's SOCK_DESTROY for exactly that connection (ss -K), in the server's namespace — the peer as ss printed it;
        // whether it worked is seen at the next look (ss ends 0 also when nothing matched)
        'reset' => function (int $pid, string $peer, int $pport, int $port) use ($run): void {
            $run(['nsenter', '-t', (string) $pid, '-n', 'ss', '-K', '-tnH', 'state', 'established', 'dst', $peer, 'dport', '=', ":$pport", 'sport', '=', ":$port"], 10);
        },
        'sleep' => $o['sleep'] ?? function (int $s): void {
            sleep($s);
        },
        // a player that did not come back: the office's notification (jackLiveTell()) — the tests: a stand-in
        'tell' => $o['tell'] ?? fn (array $ask, array $s, int $time): bool => jackLiveTell($ask, $s, $time),
        // shfs gone after a gdb switch: the alert (jackGdbAlarm()) — the tests: a stand-in
        'alarm' => $o['alarm'] ?? fn (array $ask, array $g): bool => jackGdbAlarm($ask, $g),
    ];
}

/** The Team Lead's point, only while «make the running playback read the pool copy» is on: nsenter and ss there */
function jackLiveFinding(?array $settings, ?callable $tools = null): ?array
{
    if (!jackLiveSettings($settings)['switch']) {
        return null;
    }
    $missing = ($tools ?? jackLiveHost()['tools'])();
    return finding('live_tools', 'recommended', !$missing, ['missing' => implode(', ', $missing)], '#/jack/setup');
}

// ===================================================================== his page

/** For his state: the four settings, a fetch at work, what he fetched (newest first), the players he met (newest first) */
function jackLiveState(?array $settings, string $dir = JACK_DATA): array
{
    $players = [];
    foreach (jackLivePlayers($dir) as $key => $p) {
        $players[] = ['key' => (string) $key] + $p;
    }
    usort($players, fn (array $a, array $b): int => $b['at'] <=> $a['at']);
    return jackLiveSettings($settings) + ['running' => jackLiveRunning(), 'entries' => jackLiveEntries($dir), 'players' => $players, 'after' => JACK_LIVE_AFTER,
        'gdb_status' => jackGdbPage()];
}
