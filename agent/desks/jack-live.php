<?php
declare(strict_types=1);

/*
 * Jack Streamer «live» (GitHub issue #24, 2026-12-02): what plays right now from the array is fetched onto the pool, and —
 * when the user switches that on too — the running playback is made to read the pool copy, so the array disk can sleep
 * during the film. Off by default. The owner's limits: no debugger inside Unraid's shfs, nothing that relies on RAM (page
 * cache), no server restart; Plex + transcoding is fetched but never switched.
 *
 * What was measured (the coordinator, test VM with real disks; Jellyfin 12.4, Emby 4.10.1, Plex 1.43.5): direct play and
 * direct stream are one HTTP request of the player = one open file on /mnt/diskN inside shfs, for as long as that request
 * lives — also after a pool copy exists and the array file is gone; every NEW request opens the pool copy. A reset of that
 * one TCP connection (kernel SOCK_DESTROY via `ss -K` in the server's network namespace) makes the player ask again from
 * where it was (Chrome, VLC, an ffmpeg player with reconnect) — or stop (an ffmpeg player without reconnect): learnt per
 * player. Transcoding on Jellyfin/Emby: `DELETE /Videos/ActiveEncodings` ends that one ffmpeg, the next segment request
 * starts a new one on the pool copy. Plex has no such call.
 *
 * Three settings in his setup («More»): `live` (off), `live_wait` (minutes a playback must run before he fetches it, 1–30,
 * 2), `live_switch` (off). The parts:
 *
 *   the look     every JACK_LIVE_EVERY s while `live` is on and none of his runs (nor a fetch) goes: his tick starts ONE
 *                child `php agent.php job jack-playing` (jackLiveLookJob()) — the servers' sessions, the candidate
 *                (jackLiveCandidates()), and for one whose wait is over the fetch job via hostLaunch()
 *   the fetch    `php agent.php job embycache live` (the plugin-update guard's pattern covers it): his run's refusals
 *                (jackRunCheck(), Unraid's mover, a backup's local part, Ms. Moverelli), then MediaCache's run in its
 *                mode `--live` (jack-run.php: the run's own copy routine for this one file, his lock, his list)
 *   the switch   only with `live_switch`, only after a fetch that passed its size check: jackLiveSwitch()
 *
 * Files: RAM (RUNDIR_FILES) jack-playing-seen.json (first seen per session and item), jack-playing-ask.json (the candidate
 * handed to the fetch), jack-playing-run.json (the fetch at work); his data folder live.json (what he fetched, ≤ 20),
 * live-players.json (what he learnt per player), live-status.json (the fetch's result as the run wrote it).
 */

const JACK_LIVE_EVERY      = 60;          // s between two looks
const JACK_LIVE_WAIT       = 2;           // minutes a playback must run (the default)
const JACK_LIVE_WAIT_MAX   = 30;
const JACK_LIVE_SEEN       = 'jack-playing-seen.json';
const JACK_LIVE_ASK        = 'jack-playing-ask.json';
const JACK_LIVE_RUN        = 'jack-playing-run.json';
const JACK_LIVE_JOB        = 'jack-playing';
const JACK_LIVE_LOG        = 'live.json';
const JACK_LIVE_PLAYERS    = 'live-players.json';
const JACK_LIVE_STATUS     = 'live-status.json';
const JACK_LIVE_KEEP       = 20;          // fetches kept for his page
const JACK_LIVE_PLAYERS_MAX = 100;        // players learnt
const JACK_LIVE_SEEN_MAX   = 50;          // sessions remembered between two looks
const JACK_LIVE_FILM_BYTES = 16 << 20;    // a connection that carried this much is a film's, never an API call's
const JACK_LIVE_AFTER      = 30;          // s after the switch before the sessions are asked once more
const JACK_LIVE_TYPES      = ['emby', 'jellyfin', 'plex'];

$GLOBALS['jackLiveLook'] = null;         // the look child at work: ['process', 'since'] — null otherwise
$GLOBALS['jackLiveLast'] = 0;            // when the last look was started (hrtime, s)

// ===================================================================== the settings

/** The three settings as they are meant: off unless a real true; the wait an int 1–30 (else the default) */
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
 * One server's sessions as the look takes them — only those playing a file: {id, user_id, user, item, title, path, paused,
 * method (direct|transcode), device_id, play_session, client, version, device, address}. The play method: Jellyfin/Emby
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
            if ($path === '') {
                continue;
            }
            $player = (array) ($m['Player'] ?? []);
            $show = jackLiveText($m['grandparentTitle'] ?? '', 120);
            $out[] = ['id' => jackLiveText($m['Session']['id'] ?? ($m['sessionKey'] ?? ''), 64), 'user_id' => jackLiveText($m['User']['id'] ?? '', 64),
                'user' => jackLiveText($m['User']['title'] ?? ''), 'item' => jackLiveText($m['ratingKey'] ?? '', 64),
                'title' => ($show !== '' ? "$show – " : '') . jackLiveText($m['title'] ?? '', 120), 'path' => $path,
                'paused' => ($player['state'] ?? '') === 'paused',
                'method' => isset($m['TranscodeSession']) || ($part['decision'] ?? '') === 'transcode' ? 'transcode' : 'direct',
                'device_id' => jackLiveText($player['machineIdentifier'] ?? '', 128), 'play_session' => '',
                'client' => jackLiveText($player['product'] ?? ''), 'version' => jackLiveText($player['version'] ?? '', 40),
                'device' => jackLiveText(($player['title'] ?? '') ?: ($player['platform'] ?? '')), 'address' => jackLiveAddress($player['address'] ?? '')];
        }
        return $out;
    }
    foreach (is_array($raw) && array_is_list($raw) ? $raw : [] as $s) {
        $item = is_array($s) ? ($s['NowPlayingItem'] ?? null) : null;
        $path = is_array($item) && is_string($item['Path'] ?? null) ? $item['Path'] : '';
        if ($path === '') {
            continue;
        }
        $ps = (array) ($s['PlayState'] ?? []);
        $series = jackLiveText($item['SeriesName'] ?? '', 120);
        $out[] = ['id' => jackLiveText($s['Id'] ?? '', 64), 'user_id' => jackLiveText($s['UserId'] ?? '', 64), 'user' => jackLiveText($s['UserName'] ?? ''),
            'item' => jackLiveText($item['Id'] ?? '', 64), 'title' => ($series !== '' ? "$series – " : '') . jackLiveText($item['Name'] ?? '', 120), 'path' => $path,
            'paused' => ($ps['IsPaused'] ?? false) === true,
            'method' => is_array($s['TranscodingInfo'] ?? null) || ($ps['PlayMethod'] ?? '') === 'Transcode' ? 'transcode' : 'direct',
            'device_id' => jackLiveText($s['DeviceId'] ?? '', 128), 'play_session' => jackLiveText($ps['PlaySessionId'] ?? ($s['PlaySessionId'] ?? ''), 128),
            'client' => jackLiveText($s['Client'] ?? ''), 'version' => jackLiveText($s['ApplicationVersion'] ?? '', 40),
            'device' => jackLiveText($s['DeviceName'] ?? ''), 'address' => jackLiveAddress($s['RemoteEndPoint'] ?? '')];
    }
    return $out;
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
 * The candidate, pure. $looked: [{inst, server, type, url, sessions (null: no answer)}]; $seen: key => {first, tried} from the
 * look before (a session not seen now, or paused, starts anew); $o: now, wait (s), valid (the people he looks after; [] =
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
            $key = jackLiveKey((int) $l['inst'], $s);
            if ($s['paused']) {
                $why[$key] = 'paused';                     // a pause starts the count again
                continue;
            }
            $was = $seen[$key] ?? null;
            $new[$key] = ['first' => is_int($was['first'] ?? null) ? $was['first'] : $now, 'tried' => ($was['tried'] ?? false) === true];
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
            if ($new[$key]['tried']) {
                $why[$key] = 'tried';                      // fetched or tried once in this playback: never again in it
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
 * fetch job (one at a time). $o (the tests): dir, run_dir, host (JackPlanHost: the tape), busy (callable), env, disk
 * (callable rel → disk), launch (callable), now.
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
    $busy = ($o['busy'] ?? fn (): bool => jackAnyRunning() || jackLiveRunning() || (function_exists('moverelliBusy') && moverelliBusy()))();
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
        'now' => $o['now'] ?? time(), 'wait' => $live['wait'] * 60, 'valid' => array_map('strval', $cfg['valid_users']), 'busy' => $busy,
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
    if ($c !== null) {
        $r['seen'][jackLiveKey($c['inst'], $c['session'])]['tried'] = true;
    }
    writeAtomic("$runDir/" . JACK_LIVE_SEEN, jsonEncode($r['seen']), 0600, 0, 0);
    if ($c === null) {
        return 0;
    }
    writeAtomic("$runDir/" . JACK_LIVE_ASK, jsonEncode(['v' => 1, 'asked' => $o['now'] ?? time()] + $c), 0600, 0, 0);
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

/** The fetch at work (its marker in RAM: pid, boot, since) — a marker of another boot or of a process gone is none */
function jackLiveRunning(?string $runDir = null): bool
{
    $m = readJson(($runDir ?? RUN_DIR) . '/' . JACK_LIVE_RUN);
    $pid = (int) ($m['pid'] ?? 0);
    return $pid > 1 && ($m['boot'] ?? '') === jackBootId() && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'agent.php');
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
    if (!jackLiveSettings(($settings ?? 'jackReadSettings')())['on'] || ($busy ?? fn (): bool => jackAnyRunning() || jackLiveRunning())()) {
        return;
    }
    $pipes = [];
    $process = proc_open(jackLiveLookCommand(), [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    if (is_resource($process)) {
        $GLOBALS['jackLiveLook'] = ['process' => $process, 'since' => $now];
    }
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

/** MediaCache's run in its mode --live for the one file (a process of its own, his run's environment): [exit, its result] */
function jackLiveFetch(array $ask, string $dir, ?array $settings): array
{
    $status = "$dir/" . JACK_LIVE_STATUS;
    @unlink($status);
    $env = ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'HOME' => '/root', 'LANG' => 'C.UTF-8']
         + jackRunEnv($settings) + ['MEDIACACHE_RESULT' => $status] + jackPoolEnv($settings);
    $out = @fopen("$dir/live-output.txt", 'w');
    $pipes = [];
    $proc = proc_open([PHP_BINARY, __DIR__ . '/jack-run.php', '--live', $ask['rel'], '--disk', $ask['disk']],
        [0 => ['file', '/dev/null', 'r'], 1 => $out ?: ['file', '/dev/null', 'w'], 2 => $out ?: ['file', '/dev/null', 'w']], $pipes, '/', array_map('strval', $env));
    $exit = is_resource($proc) ? proc_close($proc) : 127;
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

function jackLiveRemember(array $entry, string $dir = JACK_DATA): void
{
    jackDataDir($dir);
    $entries = array_slice(array_merge([$entry], jackLiveEntries($dir)), 0, JACK_LIVE_KEEP);
    writeAtomic("$dir/" . JACK_LIVE_LOG, jsonEncode(['v' => 1, 'entries' => $entries]), 0600, 0, 0);
}

/**
 * php agent.php job embycache live: the candidate the look handed on — refused like a run (said in his list of what he
 * fetched), else MediaCache's run fetches it under his lock; then, with `live_switch`, the switch (jackLiveSwitch()). $o
 * (the tests): dir, run_dir, refuse (callable settings → ?why), fetch (callable ask → [exit, result]), switch (callable),
 * now. One at a time: his marker in RAM while it works, set under the start lock he shares with Ms. Moverelli.
 */
function jackLiveJob(array $o = []): int
{
    $dir = $o['dir'] ?? JACK_DATA;
    $runDir = $o['run_dir'] ?? RUN_DIR;
    $ask = readJson("$runDir/" . JACK_LIVE_ASK);
    @unlink("$runDir/" . JACK_LIVE_ASK);
    $now = $o['now'] ?? time();
    if (!jackLiveAskOk($ask) || $now - $ask['asked'] > 600) {
        fwrite(STDERR, "embycache live: nothing asked\n");
        return 1;
    }
    $settings = jackReadSettings($dir);
    $live = jackLiveSettings($settings);
    if (!$live['on']) {
        return 0;
    }
    $s = $ask['session'];
    $entry = ['time' => $now, 'server' => $ask['server'], 'type' => $ask['type'], 'user' => $s['user'], 'title' => $s['title'], 'rel' => $ask['rel'],
              'disk' => $ask['disk'], 'bytes' => $ask['size'], 'method' => $s['method'], 'client' => $s['client'], 'device' => $s['device']];
    $why = ($o['refuse'] ?? fn (?array $set): ?string => jackLiveRefusal($set, $dir))($settings);
    $movers = null;
    if ($why === null && !isset($o['refuse'])) {
        $movers = jackMoversLock();
        if ($movers === null || (function_exists('moverelliBusy') && moverelliBusy())) {
            $why = 'jack_moverelli_running';
        }
    }
    if ($why !== null) {
        jackMoversUnlock($movers);
        jackLiveRemember($entry + ['finished' => $now, 'result' => 'refused', 'why' => $why], $dir);
        logLine("Jack Streamer: live — {$ask['rel']} not fetched ($why)");
        return 1;
    }
    writeAtomic("$runDir/" . JACK_LIVE_RUN, jsonEncode(['pid' => getmypid(), 'boot' => jackBootId(), 'since' => $now]), 0600, 0, 0);
    jackMoversUnlock($movers);
    try {
        [$exit, $status] = ($o['fetch'] ?? fn (array $a): array => jackLiveFetch($a, $dir, $settings))($ask);
        $got = (array) ($status['live'] ?? []);
        $done = ($got['done'] ?? null) === true;
        $entry += ['finished' => $o['now'] ?? time(), 'result' => $done ? 'fetched' : 'not_fetched'];
        if (!$done) {
            $entry['why'] = is_string($got['why'] ?? null) ? $got['why'] : (($status['result'] ?? '') === 'busy' ? 'busy' : 'failed');
            logLine("Jack Streamer: live — {$ask['rel']} not fetched ({$entry['why']}, exit $exit)");
        } else {
            logLine("Jack Streamer: live — fetched {$ask['rel']} for {$s['user']} onto the pool");
            jackListNote($dir);
            $entry['switch'] = $live['switch'] ? ($o['switch'] ?? 'jackLiveSwitch')($ask, $settings, $dir) : ['result' => 'off'];
        }
        jackLiveRemember($entry, $dir);
        return $done ? 0 : 1;
    } finally {
        @unlink("$runDir/" . JACK_LIVE_RUN);
    }
}

// ===================================================================== the switch: the readings (each a pure parser of what the host says)

/** An address with its port as ss prints it («1.2.3.4:5», «[::ffff:1.2.3.4]:5», «[fe80::1%eth0]:5», «*:5»): [address, port] or null */
function jackLiveSsAddr(string $tok): ?array
{
    if (!preg_match('/^(\[[0-9a-fA-F:.%a-z0-9]+\]|[0-9.]+|\*):(\d{1,5})$/D', $tok, $m)) {
        return null;
    }
    $a = trim($m[1], '[]');
    $a = preg_replace('/%.*$/', '', $a);
    return [$a === '*' ? '*' : jackLiveAddress($a), (int) $m[2]];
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
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^\s/', $line) && $out) {
            if (preg_match('/\bbytes_sent:(\d+)/', $line, $m)) {
                $out[count($out) - 1]['bytes'] = (int) $m[1];
            }
            continue;
        }
        $addrs = array_values(array_filter(array_map('jackLiveSsAddr', preg_split('/\s+/', trim($line)) ?: [])));
        if (count($addrs) >= 2 && $addrs[0][0] !== '' && $addrs[1][0] !== '') {
            $out[] = ['local' => $addrs[0][0], 'lport' => $addrs[0][1], 'peer' => $addrs[1][0], 'pport' => $addrs[1][1],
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
                    $ports[(int) $b['HostPort']] = (int) $m[1];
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
        if (!$c['host'] && isset($c['ports'][$port])) {
            return ['pid' => $c['pid'], 'port' => $c['ports'][$port], 'container' => $c['name']];
        }
    }
    foreach ($listeners as $l) {
        if ($l['port'] === $port && $l['pids']) {
            return ['pid' => $l['pids'][0], 'port' => $port];
        }
    }
    return ['why' => 'no_process'];
}

/** What he learnt per player: key «type|client|method» => {type, client, method, result: fine|failed, at} */
function jackLivePlayers(string $dir = JACK_DATA): array
{
    $j = readJson("$dir/" . JACK_LIVE_PLAYERS);
    return array_filter(($j['v'] ?? null) === 1 && is_array($j['players'] ?? null) ? $j['players'] : [],
        fn ($p) => is_array($p) && in_array($p['result'] ?? null, ['fine', 'failed'], true) && is_int($p['at'] ?? null));
}

function jackLivePlayerKey(string $type, string $client, string $method): string
{
    return "$type|$client|$method";
}

/** One player learnt: failed stays failed (a later «fine» of the same key never undoes it — only «Forget» on his page) */
function jackLiveLearn(string $dir, string $type, string $client, string $method, bool $fine, int $now): void
{
    $all = jackLivePlayers($dir);
    $key = jackLivePlayerKey($type, $client, $method);
    if (($all[$key]['result'] ?? null) === 'failed') {
        return;
    }
    $all[$key] = ['type' => $type, 'client' => $client, 'method' => $method, 'result' => $fine ? 'fine' : 'failed', 'at' => $now];
    if (count($all) > JACK_LIVE_PLAYERS_MAX) {
        uasort($all, fn (array $a, array $b): int => [$b['result'] === 'failed', $b['at']] <=> [$a['result'] === 'failed', $a['at']]);
        $all = array_slice($all, 0, JACK_LIVE_PLAYERS_MAX, true);
    }
    jackDataDir($dir);
    writeAtomic("$dir/" . JACK_LIVE_PLAYERS, jsonEncode(['v' => 1, 'players' => $all]), 0600, 0, 0);
}

/** Action live_forget: what he learnt of one player forgotten (the key as his page lists it) */
function jackLiveForget(string $key, string $dir = JACK_DATA): array
{
    $all = jackLivePlayers($dir);
    if (!isset($all[$key])) {
        throw new Problem('unknown_target', ['target' => mb_substr($key, 0, 80)]);
    }
    unset($all[$key]);
    writeAtomic("$dir/" . JACK_LIVE_PLAYERS, jsonEncode(['v' => 1, 'players' => (object) $all]), 0600, 0, 0);
    logLine("Jack Streamer: live — forgot what he learnt of the player $key");
    return ['ok' => true, 'state' => jackScan()];
}

// ===================================================================== the switch: the decision

/**
 * What to do with the playback just fetched, pure. $ask: the look's candidate; $now: the server's sessions now (null: no
 * answer); $learnt: jackLivePlayers(); $net: jackLiveServerNet() (direct only); $conns: jackLiveConnections() in its
 * namespace. Answer {do: encoding|reset|none, why?, conn?}:
 *   gone            the playback is no longer there (or no answer)
 *   transcoding     Jellyfin/Emby: end that one transcoding (ActiveEncodings) — needs DeviceId and PlaySessionId (no_ids)
 *                   Plex: none (plex_transcode) — Plex has no call that ends only that one
 *   direct          reset the film's connection: only with the server on this machine (net's why), exactly one session of
 *                   that server at that address (shared_address; none known: no_address), at least one connection from it
 *                   that carried a film's bytes (no_connection) — the one that carried most
 *   learnt          a player (server type + client + play method) that did not come back once is never interrupted again
 */
function jackLiveSwitchDecide(array $ask, ?array $now, array $learnt, ?array $net, array $conns): array
{
    $s = null;
    foreach ($now ?? [] as $x) {
        if ($x['id'] === $ask['session']['id'] && $x['item'] === $ask['session']['item']) {
            $s = $x;
        }
    }
    if ($s === null) {
        return ['do' => 'none', 'why' => $now === null ? 'no_answer' : 'gone'];
    }
    if (($learnt[jackLivePlayerKey($ask['type'], $s['client'], $s['method'])]['result'] ?? null) === 'failed') {
        return ['do' => 'none', 'why' => 'learnt'];
    }
    if ($s['method'] === 'transcode') {
        if ($ask['type'] === 'plex') {
            return ['do' => 'none', 'why' => 'plex_transcode'];
        }
        return $s['device_id'] === '' || $s['play_session'] === '' ? ['do' => 'none', 'why' => 'no_ids'] : ['do' => 'encoding', 'session' => $s];
    }
    if ($net === null || isset($net['why'])) {
        return ['do' => 'none', 'why' => $net['why'] ?? 'no_process'];
    }
    if ($s['address'] === '') {
        return ['do' => 'none', 'why' => 'no_address'];
    }
    if (count(array_filter($now, fn (array $x): bool => $x['address'] === $s['address'])) !== 1) {
        return ['do' => 'none', 'why' => 'shared_address'];
    }
    $film = array_values(array_filter($conns, fn (array $c): bool => $c['peer'] === $s['address'] && $c['lport'] === $net['port'] && $c['bytes'] >= JACK_LIVE_FILM_BYTES));
    if (!$film) {
        return ['do' => 'none', 'why' => 'no_connection'];
    }
    usort($film, fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
    return ['do' => 'reset', 'session' => $s, 'conn' => $film[0], 'pid' => $net['pid'], 'port' => $net['port']];
}

// ===================================================================== the switch: doing it

/**
 * After a fetch that passed its size check (live_switch on): is the array copy still open (shfs's open files, read only)?
 * No — the player asked anew by itself: nothing to do. Yes — the decision (jackLiveSwitchDecide()), the call or the reset,
 * then after JACK_LIVE_AFTER s the sessions once more and shfs's open files: the same playback there and the pool copy
 * open → switched (the player learnt fine); the playback gone → not_back (the player learnt failed: never again); the
 * array copy still open → still_open; neither open → unclear (nothing learnt). $h: the host's readings and doings
 * (jackLiveHost(); the tests' stand-ins). Answer: {result: not_needed|none|switched|not_back|still_open|unclear, why?, how?}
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
    if (!in_array($onArray, ($h['open'])(), true)) {
        return ['result' => 'not_needed'];
    }
    $sessions = ($h['sessions'])($inst, $cfg);
    $direct = (bool) array_filter($sessions ?? [], fn (array $x): bool => $x['id'] === $ask['session']['id'] && $x['item'] === $ask['session']['item'] && $x['method'] === 'direct');
    $net = null;
    $conns = [];
    if ($direct) {
        $missing = ($h['tools'])();
        if ($missing) {
            return ['result' => 'none', 'why' => 'tools', 'missing' => implode(', ', $missing)];
        }
        $net = jackLiveServerNet($ask['url'], ($h['containers'])(), ($h['addrs'])(), jackLiveListeners(($h['listeners'])()));
        $conns = isset($net['pid']) ? jackLiveConnections(($h['conns'])($net['pid'], $net['port'])) : [];
    }
    $d = jackLiveSwitchDecide($ask, $sessions, jackLivePlayers($dir), $net, $conns);
    if ($d['do'] === 'none') {
        return ['result' => 'none', 'why' => $d['why']];
    }
    $s = $d['session'];
    $ok = $d['do'] === 'encoding' ? ($h['encoding'])($inst, $s['device_id'], $s['play_session'])
        : ($h['reset'])($d['pid'], $d['conn']['peer'], $d['conn']['pport'], $d['port']);
    if (!$ok) {
        return ['result' => 'none', 'why' => $d['do'] === 'encoding' ? 'call_failed' : 'reset_failed', 'how' => $d['do']];
    }
    logLine("Jack Streamer: live — " . ($d['do'] === 'encoding' ? 'ended the transcoding' : 'reset the connection') . " of {$s['user']}'s playback ({$s['client']}) to switch it to the pool copy");
    ($h['sleep'])(JACK_LIVE_AFTER);
    $after = ($h['sessions'])($inst, $cfg);
    $open = ($h['open'])();
    $back = false;
    foreach ($after ?? [] as $x) {
        $back = $back || ($x['id'] === $s['id'] && $x['item'] === $s['item']);
    }
    $result = match (true) {
        $after === null                 => 'unclear',
        !$back                          => 'not_back',
        in_array($onArray, $open, true) => 'still_open',
        in_array($onPool, $open, true)  => 'switched',
        default                         => 'unclear',
    };
    if (in_array($result, ['switched', 'not_back'], true)) {
        jackLiveLearn($dir, $ask['type'], $s['client'], $s['method'], $result === 'switched', $now ?? time());
    }
    logLine("Jack Streamer: live — the switch of {$s['user']}'s playback: $result");
    return ['result' => $result, 'how' => $d['do']];
}

/** The host's readings and doings for the switch: shfs's open files (read only), the sessions, Docker, ss, nsenter, the call */
function jackLiveHost(): array
{
    return [
        // every open file of every shfs process (the user share's), as /proc shows them: read only — never attached to, never signalled
        'open' => function (): array {
            $out = [];
            foreach (glob('/proc/[0-9]*/comm', GLOB_NOSORT) ?: [] as $comm) {
                if (trim((string) @file_get_contents($comm, false, null, 0, 32)) !== 'shfs') {
                    continue;
                }
                $fd = dirname($comm) . '/fd';
                foreach (@scandir($fd) ?: [] as $n) {
                    $l = ctype_digit($n) ? @readlink("$fd/$n") : false;
                    if (is_string($l) && str_starts_with($l, '/mnt/')) {
                        $out[] = $l;
                    }
                }
            }
            return $out;
        },
        'sessions' => fn (array $inst, array $cfg): ?array => jackLiveAsk($inst, $cfg, new JackPlanLive()),
        'tools' => fn (): array => array_values(array_filter(['nsenter', 'ss'], fn (string $t): bool => !array_filter(['/usr/bin', '/bin', '/usr/sbin', '/sbin'],
            fn (string $d): bool => is_executable("$d/$t")))),
        'containers' => function (): array {
            $out = [];
            foreach (houseContainers() as $c) {
                if (!empty($c['running']) && ($c = jackLiveContainer(houseInspect($c['name']) ?? [])) !== null) {
                    $out[] = $c;
                }
            }
            return $out;
        },
        'addrs' => function (): array {
            [, $text] = run(['ip', '-o', 'addr', 'show'], 10);
            preg_match_all('#\binet6?\s+([0-9a-fA-F:.]+)/#', (string) $text, $m);
            return array_values(array_unique(array_merge(['127.0.0.1', '::1', 'localhost', strtolower((string) gethostname()), strtolower(jackHostIp())],
                array_map('jackLiveAddress', $m[1]))));
        },
        'listeners' => fn (): string => (string) run(['ss', '-tlnpH'], 10)[1],
        'conns' => fn (int $pid, int $port): string => (string) run(['nsenter', '-t', (string) $pid, '-n', 'ss', '-tniH', 'state', 'established', "( sport = :$port )"], 10)[1],
        // the kernel's SOCK_DESTROY for exactly that connection (ss -K), in the server's namespace
        'reset' => fn (int $pid, string $peer, int $pport, int $port): bool => run(['nsenter', '-t', (string) $pid, '-n', 'ss', '-K', '-tnH', 'state', 'established',
            'dst', $peer, 'dport', '=', ":$pport", 'sport', '=', ":$port"], 10)[0] === 0,
        'encoding' => fn (array $inst, string $device, string $playSession): bool => jackLiveEndEncoding($inst, $device, $playSession),
        'sleep' => function (int $s): void {
            sleep($s);
        },
    ];
}

/** Jellyfin/Emby: DELETE /Videos/ActiveEncodings for one device and play session — the key in a header file, never on a command line */
function jackLiveEndEncoding(array $inst, string $device, string $playSession): bool
{
    @mkdir(RUN_DIR, 0700, true);
    $headers = RUN_DIR . '/jack-headers.' . getmypid();
    file_put_contents($headers, jackKeyHeader($inst['type'], jpStr($inst['api_key'])) . "\n");
    chmod($headers, 0600);
    try {
        [$exit] = hostNet(['curl', '-s', '-S', '-f', '-m', '15', '-X', 'DELETE', '-H', "@$headers",
            $inst['url'] . '/Videos/ActiveEncodings?' . http_build_query(['deviceId' => $device, 'playSessionId' => $playSession])], 20);
    } finally {
        @unlink($headers);
    }
    return $exit === 0;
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

/** For his state: the three settings, a fetch at work, what he fetched (newest first), the players he learnt (newest first) */
function jackLiveState(?array $settings, string $dir = JACK_DATA): array
{
    $players = [];
    foreach (jackLivePlayers($dir) as $key => $p) {
        $players[] = ['key' => (string) $key] + $p;
    }
    usort($players, fn (array $a, array $b): int => $b['at'] <=> $a['at']);
    return jackLiveSettings($settings) + ['running' => jackLiveRunning(), 'entries' => jackLiveEntries($dir), 'players' => $players, 'after' => JACK_LIVE_AFTER];
}
