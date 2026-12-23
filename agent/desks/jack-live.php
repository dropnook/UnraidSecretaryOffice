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
 * Four settings in his setup («More»): `live` (off), `live_wait` (minutes a playback must run before he fetches it, 1–30,
 * 2), `live_switch` (off: «switch the running playback inside Unraid (loads gdb)»), `live_sleep` (on, under the switch:
 * «afterwards put the disk and parity to sleep» — round 13, the owner 2026-12-04). The parts:
 *
 *   the look     every JACK_LIVE_EVERY s while `live` is on and none of his runs (nor a fetch) goes: his tick starts ONE
 *                child `php agent.php job jack-playing` (jackLiveLookJob()) — the servers' sessions, the candidate
 *                (jackLiveCandidates()), and for one whose wait is over the fetch job via hostLaunch()
 *   the fetch    `php agent.php job embycache live` (the plugin-update guard's pattern covers it): his run's refusals
 *                (jackRunCheck(), Unraid's mover, a backup's local part, Ms. Moverelli), then MediaCache's run in its
 *                mode `--live` (jack-run.php: the run's own copy routine for this one file, his lock, his list)
 *   the switch   only with `live_switch`, only after a fetch that passed its size check: jackLiveSwitch() → jackGdbSwitch()
 *   the sleep    with `live_sleep`, once the whole set is fetched and the playback no longer reads the array: the disks
 *                read from and parity spun down as Unraid's button does, when nothing else needs them (jackLiveSleep())
 *
 * 1.97.4 (the owner, 2026-12-05): `live_reserve` (5–50 %, 10; shown under the switch while «live» is on) — the regular run
 * plans to (100 − it) % of the budget (jack-plan.php jackPlanRunBudget()), the fetch still to the whole budget, so the
 * room is there when the kids press play. What a fetch put on his list counts there (jackLiveHeld()) until the next real
 * run: it keeps it while it plays or when the plan wants it (resume — then inside the run's share), else gives it back;
 * so one fetch never fills the reserve for good. And `run_sleep` (on): after a regular run the disks it used and parity
 * through jackLiveSleep() (jackRunSleep(), below).
 *
 * What he remembers of a playback lasts as long as the playback (issue 28: a film fetched once was never fetched again —
 * Jellyfin's session number is the same for every playback on a device): jackLivePlaying(). A playback is over when its title
 * is missing from that session in a VALID answer of the server; paused is still going on, no answer forgets nothing.
 *
 * Files: RAM (RUNDIR_FILES) jack-playing-seen.json (first seen per session and item), jack-playing-tried.json (playbacks a
 * fetch was attempted for), jack-playing-said.json (what his list already says of a playback, a Plex conversion's file),
 * jack-playing-ask.json (the candidate handed to the fetch), jack-playing-run.json (the fetch at work); his data folder live.json (what he fetched, ≤ 20),
 * live-status.json (the fetch's result as the run wrote it). A live-players.json of rounds 5–7 is read by nothing.
 */

const JACK_LIVE_EVERY      = 60;          // s between two looks
const JACK_LIVE_WAIT       = 2;           // minutes a playback must run (the default)
const JACK_LIVE_WAIT_MAX   = 30;
const JACK_LIVE_SEEN       = 'jack-playing-seen.json';
const JACK_LIVE_ASK        = 'jack-playing-ask.json';
const JACK_LIVE_RUN        = 'jack-playing-run.json';
const JACK_LIVE_TRIED      = 'jack-playing-tried.json';   // playbacks a fetch was attempted for (the fetch job adds, the look forgets)
const JACK_LIVE_TRIED_LOCK = 'jack-playing-tried.lock';   // the two of them, one after the other
const JACK_LIVE_SAID       = 'jack-playing-said.json';    // what was said of a playback, a Plex conversion's file (only the look writes it)
const JACK_LIVE_RETRY      = 1800;        // s after which a FAILED attempt may be made again within the same playback
const JACK_LIVE_GAP        = 21600;       // s without a look (off, let go, the array stopped): the playback then isn't the one from before
const JACK_LIVE_PATH_ASKS  = 3;           // looks that ask Plex for a conversion's file when it doesn't answer; answered: never again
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
// a playback the look passed over, said in his list once per playback (1.97.4, a user: «live» on, his budget full from the
// night run, and his page said only «nothing fetched yet»): what the owner can act on or should know. Never what passes by
// itself (waiting, paused, busy, one at a time: an entry a minute), nor not_his_share / not_on_array (as before). 2.0.3:
// `tried` (attempted in this playback and the file isn't on the pool), `no_path` (Plex converts and names no file)
const JACK_LIVE_SKIP_TOLD  = ['budget', 'room', 'not_his', 'on_pool', 'tried', 'no_path'];

$GLOBALS['jackLiveLook'] = null;         // the look child at work: ['process', 'since'] — null otherwise
$GLOBALS['jackLiveLast'] = 0;            // when the last look was started (hrtime, s)

// ===================================================================== the settings

/**
 * The settings as they are meant: off unless a real true; the wait an int 1–30 (else the default); the switch
 * (inside Unraid with gdb — round 8: the only way) only with «live». A `live_gdb` of round 7 is read by nothing. Round 13:
 * `live_sleep` («afterwards put the disk and parity to sleep», ON by default — only a real false turns it off) only with
 * the switch (without it the playback reads the array copy to its end).
 */
function jackLiveSettings(?array $s): array
{
    $wait = $s['live_wait'] ?? null;
    $on = ($s['live'] ?? null) === true;
    $switch = $on && ($s['live_switch'] ?? null) === true;
    return ['on' => $on, 'wait' => is_int($wait) && $wait >= 1 && $wait <= JACK_LIVE_WAIT_MAX ? $wait : JACK_LIVE_WAIT,
            'switch' => $switch, 'sleep' => $switch && ($s['live_sleep'] ?? null) !== false];
}

/**
 * jackSave()'s strict check of the four (a key missing keeps what is saved): booleans only, the wait an int 1–30; 1.97.4:
 * the room for live in the budget `live_reserve` an int 5–50 (jackPlanReservePercent()), `run_sleep` a boolean
 */
function jackLiveSaveCheck(array $in): void
{
    if (array_key_exists('live_reserve', $in) && (!is_int($in['live_reserve']) || $in['live_reserve'] < JACK_PLAN_RESERVE_MIN || $in['live_reserve'] > JACK_PLAN_RESERVE_MAX)) {
        throw new Problem('bad_request');
    }
    foreach (['live', 'live_switch', 'live_sleep', 'run_sleep'] as $k) {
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
 * Plex names NO file while it converts — also when it only repacks (video and audio «copy»): the Part describes the stream
 * it makes (measured on Plex 2026-12-23; direct play has `file`). Such a session of a library title carries `lookup`
 * {media, part} — the ids of the version played, the same as in /library/metadata/<ratingKey> (jackLivePlexPaths()); live TV
 * and a session without a Part carry none.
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
            // several versions or parts: the one marked «selected»
            $chosen = fn (mixed $list): array => (array) (array_values(array_filter((array) $list, fn ($x) => is_array($x) && !empty($x['selected'])))[0] ?? ((array) $list)[0] ?? []);
            $media = $chosen($m['Media'] ?? []);
            $part = $chosen($media['Part'] ?? []);
            $path = is_string($part['file'] ?? null) ? $part['file'] : '';
            $converts = isset($m['TranscodeSession']) || ($part['decision'] ?? '') === 'transcode';
            $lookup = $path === '' && $part && $converts && empty($m['live']) && preg_match('/^\d{1,18}$/D', jackLiveText($m['ratingKey'] ?? ''))
                && str_starts_with(jackLiveText($m['key'] ?? '', 200), '/library/metadata/');
            $player = (array) ($m['Player'] ?? []);
            $show = jackLiveText($m['grandparentTitle'] ?? '', 120);
            $out[] = ['id' => jackLiveText($m['Session']['id'] ?? ($m['sessionKey'] ?? ''), 64), 'user_id' => jackLiveText($m['User']['id'] ?? ($player['userID'] ?? ''), 64),      // a server not signed in at plex.tv: `User` is empty
                'user' => jackLiveText($m['User']['title'] ?? ''), 'item' => jackLiveText($m['ratingKey'] ?? '', 64),
                'title' => ($show !== '' ? "$show – " : '') . jackLiveText($m['title'] ?? '', 120), 'path' => $path,
                'paused' => ($player['state'] ?? '') === 'paused',
                'method' => $converts ? 'transcode' : 'direct',
                'client' => jackLiveText($player['product'] ?? ''), 'device' => jackLiveText(($player['title'] ?? '') ?: ($player['platform'] ?? '')),
                'kind' => jackLiveKind($m['type'] ?? ''), 'name' => jackLiveText($m['title'] ?? '', 120), 'series' => $show,
                'series_id' => jackLiveText($m['grandparentRatingKey'] ?? '', 64), 'season' => jackLiveIndex($m['parentIndex'] ?? null),
                'episode' => jackLiveIndex($m['index'] ?? null)]
                + ($lookup ? ['lookup' => ['media' => jackLiveText($media['id'] ?? '', 20), 'part' => jackLiveText($part['id'] ?? '', 20)]] : []);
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

/**
 * One server's sessions asked (Jellyfin/Emby /Sessions, Plex /status/sessions) through the plan's client — null: no answer.
 * Plex names its owner «1» in a session, his settings and the plan know them by their plex.tv id: named by that here
 * (issue 25: the owner's own playback was «not among the people in my setup»). An answer in another shape than a list of
 * sessions is no answer: nothing is forgotten by it (jackLivePlaying()). $n: the server's place in his settings; $said:
 * what is known of the playbacks (JACK_LIVE_SAID) — a Plex conversion's file is asked for once per playback and kept there.
 */
function jackLiveAsk(array $inst, array $cfg, JackPlanHost $host, string $runDir = RUN_DIR, int $n = 0, array &$said = []): ?array
{
    try {
        $api = JackPlanServer::forInstance($inst, $cfg['api_timeout'], $host);
        $got = $api->get($inst['type'] === 'plex' ? '/status/sessions' : '/Sessions');
        $raw = json_decode((string) json_encode($got), true);
        if ($inst['type'] === 'plex' ? !is_array($raw['Metadata'] ?? null) && (string) ($raw['size'] ?? '') !== '0' : !is_array($got)) {
            return null;
        }
        $sessions = jackLiveSessions($inst['type'], $raw);
        if ($api instanceof JackPlanPlex) {
            $sessions = jackLivePlexPaths($sessions, $api, $n, $said);
        }
        if ($api instanceof JackPlanPlex && in_array('1', array_column($sessions, 'user_id'), true)) {
            $owner = jackLivePlexOwner($api, $inst, $runDir);
            $sessions = array_map(fn (array $s): array => $s['user_id'] === '1' ? ['user_id' => $owner] + $s : $s, $sessions);
        }
        return $sessions;
    } catch (JackPlanApiError | JackPlanCrash) {
        return null;
    }
}

/**
 * The file of a Plex conversion (jackLiveSessions(): `lookup`), from the title itself: /library/metadata/<ratingKey>, the
 * Media and Part with the ids of the session. Asked once per playback and version ($said: `path`, `of`, `asks`); a server
 * that doesn't answer that is asked at JACK_LIVE_PATH_ASKS looks at most. Not to be had: `path` stays '' and `no_path` says so.
 */
function jackLivePlexPaths(array $sessions, JackPlanPlex $api, int $n, array &$said): array
{
    foreach ($sessions as $i => $s) {
        if (!isset($s['lookup'])) {
            continue;
        }
        $key = jackLiveKey($n, $s);
        $of = "{$s['lookup']['media']}/{$s['lookup']['part']}";
        $was = $said[$key] ?? [];
        if (($was['of'] ?? null) !== $of) {
            $was = ['of' => $of, 'path' => null, 'asks' => 0] + $was;
        }
        if (!is_string($was['path'] ?? null) && (int) ($was['asks'] ?? 0) < JACK_LIVE_PATH_ASKS) {
            $was['asks'] = (int) ($was['asks'] ?? 0) + 1;
            try {
                $was['path'] = jackLivePlexFile(json_decode((string) json_encode($api->get("/library/metadata/{$s['item']}")), true), $s['item'], $s['lookup']);
            } catch (JackPlanApiError | JackPlanCrash) {
                // no answer: the next look asks again
            }
        }
        $said[$key] = $was;
        $sessions[$i]['path'] = is_string($was['path'] ?? null) ? $was['path'] : '';
        $sessions[$i]['no_path'] = $sessions[$i]['path'] === '' && (is_string($was['path'] ?? null) || $was['asks'] >= JACK_LIVE_PATH_ASKS);
    }
    return $sessions;
}

/** The file in a title's own answer: the Part with the session's ids — never a guess between several; a session without ids: only when the title has one file */
function jackLivePlexFile(mixed $raw, string $item, array $lookup): string
{
    $files = [];
    foreach ((array) (is_array($raw) ? ($raw['Metadata'] ?? []) : []) as $m) {
        if (!is_array($m) || jackLiveText($m['ratingKey'] ?? '', 64) !== $item) {
            continue;
        }
        foreach ((array) ($m['Media'] ?? []) as $media) {
            foreach ((array) (is_array($media) ? ($media['Part'] ?? []) : []) as $part) {
                if (is_array($part) && is_string($part['file'] ?? null) && $part['file'] !== '') {
                    $files[] = [jackLiveText($media['id'] ?? '', 20), jackLiveText($part['id'] ?? '', 20), $part['file']];
                }
            }
        }
    }
    if ($lookup['media'] === '' || $lookup['part'] === '') {
        return count($files) === 1 ? $files[0][2] : '';
    }
    foreach ($files as [$media, $part, $file]) {
        if ($media === $lookup['media'] && $part === $lookup['part']) {
            return $file;
        }
    }
    return '';
}

/** The owner's plex.tv id, asked at plex.tv once a day per server (kept in RAM under the hash of address and key); not to be had: the last one known, else «admin», as his setup stores them then */
function jackLivePlexOwner(JackPlanPlex $api, array $inst, string $runDir): string
{
    $file = "$runDir/jack-plex-owner.json";
    $key = hash('sha256', $inst['url'] . "\n" . jpStr($inst['api_key']));
    $kept = readJson($file) ?? [];
    $row = $kept[$key] ?? null;
    if (is_string($row['id'] ?? null) && $row['id'] !== '' && is_int($row['at'] ?? null) && abs(time() - $row['at']) < 86400) {
        return $row['id'];
    }
    $id = $api->ownerId();
    if ($id === '') {
        return is_string($row['id'] ?? null) && $row['id'] !== '' ? $row['id'] : 'admin';
    }
    writeAtomic($file, jsonEncode(array_slice([$key => ['id' => $id, 'at' => time()]] + $kept, 0, 8, true)));
    return $id;
}

// ===================================================================== the look: which playback to fetch

/** A session's key between two looks: the server, the session, the item (another film in the same session starts anew) */
function jackLiveKey(int $inst, array $s): string
{
    return "$inst|{$s['id']}|{$s['item']}";
}

/**
 * What is remembered of playbacks ($marks: jackLiveKey() => fields), reduced to those still going on — pure. $looked as
 * jackLiveCandidates() gets it. Gone: the title is no longer in that session in the server's valid answer (issue 28), the
 * server is no longer in his settings, or he hasn't looked for JACK_LIVE_GAP s (`seen`: the last look that didn't say
 * otherwise). Kept: a paused one, and everything of a server that didn't answer.
 */
function jackLivePlaying(array $marks, array $looked, int $now): array
{
    $there = [];
    foreach ($looked as $l) {
        $there[(int) $l['inst']] = $l['sessions'] === null ? null : array_flip(array_map(fn (array $s): string => jackLiveKey((int) $l['inst'], $s), $l['sessions']));
    }
    $out = [];
    foreach ($marks as $key => $m) {
        $inst = (int) strstr((string) $key, '|', true);
        $quiet = $now - (int) ($m['seen'] ?? $now);
        if (!array_key_exists($inst, $there) || ($there[$inst] !== null && !isset($there[$inst][$key])) || $quiet < 0 || $quiet > JACK_LIVE_GAP) {
            continue;
        }
        $out[$key] = ['seen' => $now] + $m;
    }
    return $out;
}

/**
 * The candidate, pure. $looked: [{inst, server, type, url, sessions (null: no answer)}]; $seen: key => {first} from the look
 * before, on the monotonic clock (a session not seen now, or paused, starts anew); $o: now (monotonic s), tried (keys of
 * playbacks a fetch was attempted for — added by the fetch job only, never for a refusal because something else was at
 * work: round 2, A5; gone with the playback: jackLiveTriedKeep()), wait (s), valid (the people he looks after; [] =
 * everyone), busy (one of his runs, a fetch, Ms. Moverelli at work: nobody is a candidate, the count goes on), and the
 * lookups, asked in this order and only as far as needed: rel(inst, path) → his share's relative path or null; on_pool(rel);
 * disk(rel) → «diskN» (system.LOCATION) or null; size(rel, disk) → bytes or null; room(size) → null (fits) or why not.
 * Among those that pass, the one playing longest. Answer: {candidate: ?{inst, server, type, url, session, rel, disk, size},
 * seen, why: key => why not, skipped: key => {why, inst, server, type, session, rel?, size?} — a reason of JACK_LIVE_SKIP_TOLD,
 * only for a playback past the wait (a viewer not his too: a short look in is no news)}.
 */
function jackLiveCandidates(array $looked, array $seen, array $o): array
{
    $now = (int) $o['now'];
    $new = $why = $pass = $skip = [];
    foreach ($looked as $l) {
        foreach ($l['sessions'] ?? [] as $s) {
            if ($s['path'] === '' && !isset($s['lookup'])) {
                continue;                                  // plays no file (idle, live TV): never a candidate
            }
            $key = jackLiveKey((int) $l['inst'], $s);
            if ($s['paused']) {
                $why[$key] = 'paused';                     // a pause starts the count again
                continue;
            }
            $was = $seen[$key] ?? null;
            $new[$key] = ['first' => is_int($was['first'] ?? null) && $was['first'] <= $now ? $was['first'] : $now];
            $told = ['inst' => (int) $l['inst'], 'server' => (string) $l['server'], 'type' => (string) $l['type'], 'session' => $s];
            if ($o['valid'] && !in_array($s['user_id'], $o['valid'], true)) {
                $why[$key] = 'not_his';
                if ($now - $new[$key]['first'] >= (int) $o['wait']) {
                    $skip[$key] = ['why' => 'not_his'] + $told;
                }
                continue;
            }
            if ($s['path'] === '') {
                // Plex converts and its file isn't known: said once it can't be had (jackLivePlexPaths()), until then he waits
                $final = !empty($s['no_path']) && $now - $new[$key]['first'] >= (int) $o['wait'];
                $why[$key] = $final ? 'no_path' : 'waiting';
                if ($final) {
                    $skip[$key] = ['why' => 'no_path'] + $told;
                }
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
                $why[$key] = 'tried';                      // a fetch attempted in this playback: not again in it
                if (!($o['on_pool'])($rel)) {
                    $skip[$key] = ['why' => 'tried', 'rel' => $rel] + $told;
                }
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
        $told = ['inst' => (int) $l['inst'], 'server' => (string) $l['server'], 'type' => (string) $l['type'], 'session' => $s, 'rel' => $rel];
        if (($o['on_pool'])($rel)) {
            $why[$key] = 'on_pool';
            $skip[$key] = ['why' => 'on_pool'] + $told;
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
            if (in_array($room, JACK_LIVE_SKIP_TOLD, true)) {
                $skip[$key] = ['why' => $room, 'size' => $size] + $told;
            }
            continue;
        }
        $candidate = ['inst' => (int) $l['inst'], 'server' => (string) $l['server'], 'type' => (string) $l['type'], 'url' => (string) $l['url'],
                      'session' => $s, 'rel' => $rel, 'disk' => $disk, 'size' => $size];
    }
    if (count($new) > JACK_LIVE_SEEN_MAX) {
        uasort($new, fn (array $a, array $b): int => $b['first'] <=> $a['first']);
        $new = array_slice($new, 0, JACK_LIVE_SEEN_MAX, true);
    }
    return ['candidate' => $candidate, 'seen' => $new, 'why' => $why, 'skipped' => $skip];
}

/**
 * Room on the pool for one more file: Ms. Moverelli's limit (or his own minimum free space) after it, and his budget in total
 * — the WHOLE budget (1.97.4): the room `live_reserve` keeps is left free by the regular run only (jackPlanRunBudget())
 */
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
        foreach ([JACK_LIVE_SEEN, JACK_LIVE_TRIED, JACK_LIVE_SAID] as $f) {
            @unlink("$runDir/$f");
        }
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
    $said = array_filter(readJson("$runDir/" . JACK_LIVE_SAID) ?? [], 'is_array');
    foreach ($cfg['instances'] as $n => $inst) {
        $looked[] = ['inst' => $n, 'server' => jpStr($inst['servername']), 'type' => $inst['type'], 'url' => $inst['url'],
                     'sessions' => jackLiveAsk($inst, $cfg, $host, $runDir, (int) $n, $said)];
    }
    $said = jackLivePlaying($said, $looked, $now);
    $seen = readJson("$runDir/" . JACK_LIVE_SEEN);
    $list = "$dir/mediacache_exclude.txt";
    $r = jackLiveCandidates($looked, is_array($seen) ? $seen : [], [
        'now' => $now, 'tried' => array_keys(jackLiveTriedKeep($runDir, $looked, $now)), 'wait' => $live['wait'] * 60, 'valid' => array_map('strval', $cfg['valid_users']), 'busy' => $busy,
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
    // what it passed over, said once per playback and reason (`why` in the said file, which outlasts a pause) — never once a minute
    foreach ($r['skipped'] as $key => $k) {
        $before = (array) ($said[$key]['why'] ?? []);
        if (in_array($k['why'], $before, true)) {
            continue;
        }
        $said[$key] = ['seen' => $now, 'why' => [...$before, $k['why']]] + ($said[$key] ?? []);
        jackLiveRemember(jackLiveSkipEntry((string) $key, $k, (int) ($o['time'] ?? time())), $dir);
    }
    writeAtomic("$runDir/" . JACK_LIVE_SEEN, jsonEncode($r['seen']), 0600, 0, 0);
    writeAtomic("$runDir/" . JACK_LIVE_SAID, jsonEncode(array_slice($said, -JACK_LIVE_SEEN_MAX, null, true)), 0600, 0, 0);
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

/**
 * A playback the look passed over, as an entry of his list (the fields of jackLiveJob()'s, as far as known): `result`
 * skipped, `why`, `play` — the playback (jackLiveKey(), hashed: a session's ids stay out of his data folder)
 */
function jackLiveSkipEntry(string $key, array $k, int $time): array
{
    $s = $k['session'];
    return ['time' => $time, 'server' => $k['server'], 'type' => $k['type'], 'user' => $s['user'], 'title' => $s['title']]
        + (isset($k['rel']) ? ['rel' => $k['rel']] : []) + (is_int($k['size'] ?? null) ? ['bytes' => $k['size']] : [])
        + ['method' => $s['method'], 'client' => $s['client'], 'device' => $s['device'], 'result' => 'skipped', 'why' => $k['why'],
           'play' => substr(hash('sha256', 'uso-jack-live:' . $key), 0, 16)];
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

/**
 * Playbacks a fetch was attempted for: key => {at: when (monotonic s), ok: it was fetched, seen: jackLivePlaying()}. A
 * number alone (an agent before 2.0.3 wrote it, the RAM folder outlives an update): a failed one, so it ends by itself.
 */
function jackLiveTried(string $runDir = RUN_DIR): array
{
    $out = [];
    foreach (readJson("$runDir/" . JACK_LIVE_TRIED) ?? [] as $key => $t) {
        $t = is_int($t) ? ['at' => $t, 'ok' => false, 'seen' => $t] : $t;
        if (is_array($t) && is_int($t['at'] ?? null)) {
            $out[$key] = ['at' => $t['at'], 'ok' => ($t['ok'] ?? null) === true, 'seen' => is_int($t['seen'] ?? null) ? $t['seen'] : $t['at']];
        }
    }
    return $out;
}

/** The tried file changed by one at a time (the fetch job adds while a look forgets): $change(the entries) → the new ones, which are returned */
function jackLiveTriedChange(string $runDir, callable $change): array
{
    $lock = @fopen("$runDir/" . JACK_LIVE_TRIED_LOCK, 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    try {
        $was = jackLiveTried($runDir);
        $new = $change($was);
        if ($new !== $was) {
            uasort($new, fn (array $a, array $b): int => $b['at'] <=> $a['at']);
            writeAtomic("$runDir/" . JACK_LIVE_TRIED, jsonEncode(array_slice($new, 0, JACK_LIVE_SEEN_MAX, true)), 0600, 0, 0);
        }
        return $new;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** One more playback attempted (newest JACK_LIVE_SEEN_MAX kept); $ok: it was fetched */
function jackLiveTriedAdd(string $runDir, string $key, int $now, bool $ok = true): void
{
    jackLiveTriedChange($runDir, fn (array $t): array => [$key => ['at' => $now, 'ok' => $ok, 'seen' => $now]] + $t);
}

/** What still counts as tried after a look: only playbacks going on (jackLivePlaying()), a failed attempt for JACK_LIVE_RETRY s */
function jackLiveTriedKeep(string $runDir, array $looked, int $now): array
{
    return jackLiveTriedChange($runDir, fn (array $t): array => array_filter(jackLivePlaying($t, $looked, $now),
        fn (array $e): bool => $e['ok'] || $now - $e['at'] < JACK_LIVE_RETRY));
}

/** @return list<string> */
function jackLiveLookCommand(): array
{
    return $GLOBALS['jackLiveLookCommand'] ?? ['nice', '-n', '10', PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', JACK_LIVE_JOB];
}

/**
 * His tick: while a look goes only its end is taken up; otherwise once every JACK_LIVE_EVERY s (the monotonic clock) his
 * settings are read and — «live» on, none of his runs and no fetch at work — ONE look started as a child of its own.
 * Let go (or never hired): no look, so no fetch — his let-go leaves «live» as it is set (hired again, it is there). $hired:
 * the tests'.
 */
function jackLiveTick(?callable $settings = null, ?callable $busy = null, ?bool $hired = null): void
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
    if (!($hired ?? deskHired('jack')) || !jackLiveSettings(($settings ?? 'jackReadSettings')())['on'] || ($busy ?? fn (): bool => jackAnyRunning() || jackLiveRunning() || jackLiveHolder() !== null)()) {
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

/**
 * One more entry, newest first — said before (the same file, reason, person and server): one entry, counted (`times`, `first`,
 * `time` the last). A refusal of the same playback at every look while the mover works: when it is the newest entry. «Not
 * fetched» (`skipped`, `not_fetched`): wherever it stands in the list (2.0.3 — until then a second playback passed over for
 * the same reason said nothing at all); the look says a reason once per playback, so this counts playbacks, never minutes.
 */
function jackLiveRemember(array $entry, string $dir = JACK_DATA): void
{
    jackDataDir($dir);
    $old = jackLiveEntries($dir);
    $result = $entry['result'] ?? '';
    $same = array_flip(['rel', 'why', 'user', 'server', 'play']);
    foreach (in_array($result, ['refused', 'skipped', 'not_fetched'], true) ? $old : [] as $i => $e) {
        if ($e['result'] === $result && array_intersect_key($e, $same) == array_intersect_key($entry, $same)) {
            $entry += ['first' => (int) ($e['first'] ?? $e['time']), 'times' => (int) ($e['times'] ?? 1) + 1];
            unset($old[$i]);
            break;
        }
        if ($result === 'refused') {
            break;                       // only the newest
        }
    }
    $entries = array_slice(array_merge([$entry], $old), 0, JACK_LIVE_KEEP);
    writeAtomic("$dir/" . JACK_LIVE_LOG, jsonEncode(['v' => 1, 'entries' => $entries]), 0600, 0, 0);
}

/** One entry of his list given more keys afterwards (the sleep's outcome) — found by its time and file; gone meanwhile: nothing */
function jackLiveEntrySet(array $entry, array $more, string $dir = JACK_DATA): void
{
    $entries = jackLiveEntries($dir);
    foreach ($entries as $i => $e) {
        if ($e['time'] === $entry['time'] && ($e['rel'] ?? null) === ($entry['rel'] ?? null) && ($e['result'] ?? null) === ($entry['result'] ?? null)) {
            $entries[$i] = $more + $e;
            writeAtomic("$dir/" . JACK_LIVE_LOG, jsonEncode(['v' => 1, 'entries' => $entries]), 0600, 0, 0);
            return;
        }
    }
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
        // the array as the fetch finds it (2026-12-11): the data disks asleep, whether Unraid may write with reconstruct write —
        // for the sleep afterwards (jackLiveSleepAfter()); nothing looked at while that is off
        $start = $live['sleep'] ? ($o['start'] ?? fn (): array => jackLiveSleepStart())() : null;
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
        // attempted: not again in this playback (a failed one after JACK_LIVE_RETRY) — unless something else stood in the way
        // (a run's lock, the array stopping)
        if (!in_array($entry['why'] ?? null, ['busy', 'array', 'run_next'], true)) {
            jackLiveTriedAdd($runDir, jackLiveKey($ask['inst'], $s), $o['now'] ?? jackLiveMono(), $done);
        }
        if ($done) {
            $onFirst();
            $entry['switch'] = $switched;
        }
        jackLiveRemember($entry, $dir);
        if ($done) {
            // round 13: the whole set fetched — the disks read from and parity put to sleep when nothing else needs them
            // (his marker stays meanwhile: no new fetch, a run due waits; the entry gets the outcome afterwards)
            $sleep = ($o['sleep'] ?? fn (array $a, array $g, array $sw, array $lv, ?array $st): array => jackLiveSleepAfter($a, $g, $sw, $lv, $settings, $dir, $runDir, [], $st))(
                $ask, $got, is_array($switched) ? $switched : [], $live, $start);
            jackLiveEntrySet($entry, ['sleep' => $sleep], $dir);
        }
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
 *   none        why: settings (changed meanwhile: another server there, or the switch turned off) or a refusal of
 *               jackGdbSwitch() — nothing was done (plays array)
 *   failed      why: timeout | gdb | changed | not_moved | shfs_gone | mount_gone — after gdb ran; shfs gone or /mnt/user not
 *               answering: an alert (told). plays pool only when every fd was moved all the same
 * $o (the tests): gdb (jackGdbHost()'s stand-in), alarm (callable ask, result → bool), saved (callable → his settings now).
 */
function jackLiveSwitch(array $ask, ?array $settings, string $dir = JACK_DATA, array $o = []): array
{
    // the switch as saved NOW (review 2026-12-06): turned off while the fetch copied — gdb is neither unpacked nor run
    if (!jackLiveSettings(($o['saved'] ?? fn (): ?array => jackReadSettings($dir))())['switch']) {
        return ['result' => 'none', 'why' => 'settings', 'plays' => 'array'];
    }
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

// ===================================================================== afterwards: the disks and parity to sleep (round 13)

/*
 * The owner, 2026-12-04: «wenn die Umschaltung inkl. nachholen vom Rest im Ordner fertig ist, soll Jack die Festplatte(n)
 * spin down machen — auch parity». A live fetch MOVES: the source disk is awake from the playback and the copy, parity from
 * the deletes. Once the whole set is on the pool and the playback reads it there (switched by gdb, or Unraid held nothing on
 * the array copy), each disk read from and parity (parity2 too) is spun down exactly as Unraid's own button does
 * (`emcmd cmdSpindown=<name>`) — never a pool disk, never the flash, never an SSD — unless something still needs it:
 *   - already asleep (disks.ini `spundown`) → nothing; its spin-down delay ⟦Never⟧ (the disk's own, else ⟦Default spin down
 *     delay⟧ — disks.ini `spindownDelay` -1 = the default in var.ini, 0 = never) → left (`never`);
 *   - the array not started, a parity check or rebuild (var.ini mdResync/mdResyncPos), Unraid's mover, a run waiting for the
 *     fetch, any of the office's long jobs (a backup or its setup, a restore or drill, his runs, Ms. Moverelli's) → all left;
 *   - another playback the media servers report reads a file on the disk (its system.LOCATION) → that disk left; a server
 *     that doesn't answer → every data disk of the set left (`playback`: it may be playing from any of them);
 *   - a file open under /mnt/diskN (/proc/<pid>/fd, shfs's too; ~4 ms for 3000 fds) → left (asked before and after the wait);
 *   - not quiet: its deletes written out first (`sync -f /mnt/diskN`), then JACK_LIVE_SLEEP_QUIET s in a row in which the
 *     disk's reads and writes (/sys/block/<its sdX>/stat — measured on Unraid 7.4: /sys/block/mdNp1/stat stays all zero)
 *     don't move and nothing is in flight, waited for up to JACK_LIVE_SLEEP_MAX s. Parity only when its own counters stayed
 *     still and every data disk of the set did.
 * Data disks first, then parity; afterwards disks.ini must say spun down within JACK_LIVE_SLEEP_SETTLE s (else `emcmd`).
 * Reconstruct write («Turbo Write», the owner's nostromo 2026-12-11): the fetch's deletes on the source disk read every other
 * data disk to compute parity, so they all spin up. With Unraid writing that way (md_write_method 1, jackLiveTurbo()) every data disk
 * asleep when the fetch started (disks.ini `spundown`, jackLiveSleepStart()) and awake when the spin-down is asked goes with
 * the disks read, under every check above (`woke` in the answer); one awake before the fetch is never touched (someone else
 * uses it). They wake only once the deletes are written out, 5–12 s after the fetch (2026-12-12): disks.ini is looked at
 * again at every step of the window, a disk seen awake joins the set and waits its own still seconds.
 * The answer for live.json: {result: slept|partly|busy|off|never, disks: [the ones put to sleep], why?, left?: {name: why},
 * asked?: [the ones Unraid was asked to spin down], woke?: [after a live fetch: the ones added for reconstruct write]}.
 */
const JACK_LIVE_SLEEP_QUIET  = 30;         // s a disk must stay still before it is put to sleep
const JACK_LIVE_SLEEP_STEP   = 5;          // s between two looks at the counters (and for a stop) while waiting
const JACK_LIVE_SLEEP_MAX    = 180;        // s the wait for that may take in all
const JACK_LIVE_SLEEP_SETTLE = 15;         // s Unraid gets to show it spun down
const JACK_LIVE_SLEEP_FDS    = 200000;     // open files looked at, at most (more: «a file is open», nothing put to sleep)
const JACK_LIVE_SLEEP_WHYS   = ['array_playback', 'array', 'parity_check', 'mover', 'run', 'playback', 'open', 'io', 'data_busy', 'never', 'emcmd'];
// the office's long jobs (the plugin-update guard's pattern, plugin/unraid-secretary-office.plg) — the live fetch itself left out
const JACK_LIVE_SLEEP_JOBS   = '#^(?:(?:/usr)?(?:/bin/)?bash \S*/backup/(?:backup|setup)\.sh|(?:\S*/)?php \S*/agent/agent\.php job (?:restore|restore-drill|embycache|gather|moverelli|snapshot-bulk|backup-format)(?: |$))#';

/** One block device's counters: [reads, writes, in flight] from /sys/block/<dev>/stat — null when not there */
function jackLiveDevStat(string $dev, string $sys = '/sys/block'): ?array
{
    if (!preg_match('/^[a-z][a-z0-9]{1,15}$/D', $dev)) {
        return null;
    }
    $f = preg_split('/\s+/', trim((string) @file_get_contents("$sys/$dev/stat", false, null, 0, 512)));
    return is_array($f) && count($f) >= 9 && ctype_digit($f[0]) ? [(int) $f[0], (int) $f[4], (int) $f[8]] : null;
}

/**
 * Open files under each mount (name => mount): name => count, from every process's fds (shfs holds the real file under
 * /mnt/diskN for whatever a program opened through /mnt/user). Null: more than $max fds — not looked at to the end.
 */
function jackLiveOpenUnder(array $mounts, string $proc = '/proc', int $max = JACK_LIVE_SLEEP_FDS): ?array
{
    $count = array_fill_keys(array_keys($mounts), 0);
    $seen = 0;
    foreach (@scandir($proc) ?: [] as $pid) {
        if (!ctype_digit($pid)) {
            continue;
        }
        foreach (@scandir("$proc/$pid/fd") ?: [] as $fd) {
            if ($fd[0] === '.') {
                continue;
            }
            if (++$seen > $max) {
                return null;
            }
            $l = @readlink("$proc/$pid/fd/$fd");
            if (!is_string($l) || !str_starts_with($l, '/')) {
                continue;
            }
            foreach ($mounts as $name => $m) {
                if (str_starts_with($l, rtrim($m, '/') . '/')) {
                    $count[$name]++;
                }
            }
        }
    }
    return $count;
}

/** One of the office's long jobs at work besides this fetch (their command lines; this process and its parents left out) */
function jackLiveOfficeJob(string $proc = '/proc', ?int $self = null): bool
{
    $self ??= getmypid();
    foreach (@scandir($proc) ?: [] as $pid) {
        if (!ctype_digit($pid) || (int) $pid === $self) {
            continue;
        }
        $cmd = str_replace("\0", ' ', (string) @file_get_contents("$proc/$pid/cmdline", false, null, 0, 4096));
        if (preg_match(JACK_LIVE_SLEEP_JOBS, $cmd) && !preg_match('# job embycache live(?: |$)#', $cmd) && !jackProcUnder($self, (int) $pid, $proc)) {
            return true;
        }
    }
    return false;
}

/** What else is at work that needs the array now: mover | run — or null (the tests stand in for it) */
function jackLiveSleepBusy(): ?string
{
    if (jackMoverRunning()) {
        return 'mover';
    }
    $backup = function_exists('backupLockHolder') && backupLockHolder() !== null;
    $her = function_exists('moverelliBusy') && moverelliBusy();
    return jackLiveHolder() !== null || jackAnyRunning(false) || $backup || $her || jackLiveOfficeJob() ? 'run' : null;
}

/**
 * The array disks other playbacks read right now: every session the media servers report with a file in his shares, its disk
 * by system.LOCATION (a file on the pool is none). Null: a server didn't answer.
 *
 * @return list<string>|null
 */
function jackLiveSleepPlays(?array $settings, string $dir): ?array
{
    try {
        $env = array_map('strval', jackRunEnv($settings));
        $cfg = jackLiveConfig($dir, $env);
    } catch (Throwable) {
        return null;
    }
    $host = new JackPlanLive($env);
    $disks = [];
    $all = true;
    foreach ($cfg['instances'] as $inst) {
        $sessions = jackLiveAsk($inst, $cfg, $host);
        if ($sessions === null) {
            $all = false;
            continue;
        }
        $loc = new JackPlanLocations($cfg, $inst['_mappings'], $inst['_skip']);
        foreach ($sessions as $s) {
            $rel = $s['path'] === '' ? null : $loc->relFromDocker($s['path']);
            if ($rel === null || $rel === '' || !mb_check_encoding($rel, 'UTF-8') || in_array('..', explode('/', $rel), true)) {
                continue;
            }
            $d = jackLiveDisk($cfg, $rel);
            if ($d !== null) {
                $disks[$d] = true;
            }
        }
    }
    return $all ? array_keys($disks) : null;
}

/** Where jackLiveSleep() looks and acts — every piece a stand-in for the tests */
function jackLiveSleepHost(array $h = []): array
{
    return $h + [
        'disks'    => fn (): array => readCfg(disksIniFile(), true),
        'var'      => fn (): array => readCfg($GLOBALS['jackLiveVarIni'] ?? '/var/local/emhttp/var.ini'),
        'stat'     => fn (string $dev): ?array => jackLiveDevStat($dev),
        'open'     => fn (array $mounts): ?array => jackLiveOpenUnder($mounts),
        'busy'     => fn (): ?string => jackLiveSleepBusy(),
        'plays'    => fn (): array => [],           // the callers ask the servers (jackLiveSleepPlays()); null: one didn't answer
        'sync'     => fn (string $mount): int => run(['sync', '-f', $mount], 120)[0],
        'spindown' => fn (string $name): int => run([getenv('OFFICE_EMCMD_BIN') ?: JACK_EMCMD, "cmdSpindown=$name"], 60)[0],
        'sleep'    => fn (int $s) => sleep($s),
        'stop'     => fn (): bool => false,
        'mono'     => fn (): int => jackLiveMono(),
        'mnt'      => '/mnt',
        'quiet'    => JACK_LIVE_SLEEP_QUIET,
        'max'      => JACK_LIVE_SLEEP_MAX,
        'settle'   => JACK_LIVE_SLEEP_SETTLE,
    ];
}

/** disks.ini by disk name (sections are quoted names; `name` wins) */
function jackLiveSleepIni(array $ini): array
{
    $out = [];
    foreach ($ini as $section => $v) {
        if (is_array($v)) {
            $out[(string) ($v['name'] ?? trim((string) $section, '"'))] = $v;
        }
    }
    return $out;
}

/**
 * Put the disks read from (data disks first) and — $parity: the fetch deleted on the array — parity to sleep, unless
 * something needs them (see above). $h: jackLiveSleepHost(). Answer {result, disks, why?, left?, woke?}.
 * $asleep (jackRunSleepAsleep() at a start; null: nothing added): a data disk asleep then that Unraid shows awake — now or
 * at any look through the window, the last one right before the spin-down is asked — goes with them (`woke`), under every
 * check; its own wait for stillness starts when it is seen awake. Under reconstruct write the deletes wake the other data
 * disks only seconds later — once written out, so after the `sync -f` here (the owner's nostromo, 2026-12-12: 5–12 s).
 *
 * @param list<string> $read
 */
function jackLiveSleep(array $read, bool $parity, array $h, ?array $asleep = null): array
{
    $ini = jackLiveSleepIni(($h['disks'])());
    $var = ($h['var'])();
    $default = (string) ($var['spindownDelay'] ?? '0');
    // only an array data disk that is there and rotates (an SSD sleeps for nothing; a pool disk or the flash never)
    $isData = fn (string $name, mixed $d): bool => preg_match('/^disk\d{1,3}$/D', $name) === 1 && is_array($d) && ($d['type'] ?? '') === 'Data'
        && ($d['device'] ?? '') !== '' && ($d['rotational'] ?? '1') !== '0';
    $targets = [];
    foreach (array_unique($read) as $name) {
        if ($isData($name, $ini[$name] ?? null)) {
            $targets[$name] = $ini[$name];
        }
    }
    // the data disks asleep at the start ($asleep) and awake in this look of disks.ini, not in the set yet
    $woke = [];
    $wake = function (array $ini) use ($asleep, $read, $isData, &$targets, &$woke): array {
        $new = [];
        foreach (jackSleepWoke($asleep, $ini) as $name) {
            if (!isset($targets[$name]) && !in_array($name, $read, true) && $isData($name, $ini[$name])) {
                $targets[$name] = $new[$name] = $ini[$name];
                $woke[] = $name;
            }
        }
        return $new;
    };
    if ($wake($ini)) {
        uksort($targets, 'strnatcmp');                     // data disks in their order (disk1 … disk5)
    }
    foreach ($parity ? ['parity', 'parity2'] : [] as $name) {
        $d = $ini[$name] ?? null;
        if (is_array($d) && ($d['type'] ?? '') === 'Parity' && ($d['device'] ?? '') !== '' && !str_starts_with((string) ($d['status'] ?? ''), 'DISK_NP')
            && ($d['rotational'] ?? '1') !== '0') {
            $targets[$name] = $d;
        }
    }
    $left = [];
    $awake = [];
    $enlist = function (string $name, array $d) use ($default, &$left, &$awake): void {
        $own = (string) ($d['spindownDelay'] ?? '-1');
        if ((in_array($own, ['-1', ''], true) ? $default : $own) === '0') {
            $left[$name] = 'never';                        // its spin-down delay is «Never»: the owner keeps it spinning
        }
        $awake[$name] = $d;
    };
    foreach ($targets as $name => $d) {
        // asleep already: nothing to do — but parity is kept: the fetch's delete wakes it only seconds later (and
        // disks.ini says so later still: measured on the owner's server, 2026-12-04); asked again right before emcmd
        if (($d['spundown'] ?? '0') === '1' && !str_starts_with($name, 'parity')) {
            continue;
        }
        $enlist($name, $d);
    }
    // a parity kept although asleep counts only beside something really awake: all asleep → nothing to do, no wait
    if (!array_filter($awake, fn (array $d): bool => ($d['spundown'] ?? '0') !== '1')) {
        $awake = [];
        $left = [];
    }
    $todo = array_diff_key($awake, $left);
    $global = function () use ($h): ?string {
        $v = ($h['var'])();
        if (($v['mdState'] ?? '') !== 'STARTED') {
            return 'array';
        }
        if ((int) ($v['mdResyncPos'] ?? 0) > 0 || (int) ($v['mdResync'] ?? 0) > 0) {
            return 'parity_check';
        }
        return ($h['busy'])();
    };
    if ($todo && ($why = $global()) !== null) {
        $left += array_fill_keys(array_keys($todo), $why);
        $todo = [];
    }
    $slept = $called = [];
    if ($todo) {
        // the deletes written out now (the filesystem would write them up to half a minute later — into the window)
        foreach (array_keys($todo) as $name) {
            if (str_starts_with($name, 'disk')) {
                ($h['sync'])("{$h['mnt']}/$name");
            }
        }
        // another playback on a data disk, a file open on it: that disk left, and parity with it (no wait for them)
        $holds = function () use (&$todo, &$left, $h): void {
            $data = array_values(array_filter(array_keys($todo), fn (string $n): bool => str_starts_with($n, 'disk')));
            $plays = $data ? ($h['plays'])() : [];
            $mounts = [];
            foreach ($data as $name) {
                $mounts[$name] = "{$h['mnt']}/$name";
            }
            $open = $mounts ? ($h['open'])($mounts) : [];
            foreach ($data as $name) {
                // a server that didn't answer (null) may be playing from any of them: every data disk left (review 2026-12-06)
                $why = $plays === null || in_array($name, $plays, true) ? 'playback' : ($open === null || ($open[$name] ?? 0) > 0 ? 'open' : null);
                if ($why !== null) {
                    $left[$name] = $why;
                    unset($todo[$name]);
                }
            }
            if (array_filter($left, fn (string $w, string $n): bool => str_starts_with($n, 'disk') && in_array($w, ['playback', 'open'], true), ARRAY_FILTER_USE_BOTH)) {
                foreach (array_keys($todo) as $name) {
                    if (str_starts_with($name, 'parity')) {
                        $left[$name] = 'data_busy';
                        unset($todo[$name]);
                    }
                }
            }
        };
        $holds();
        // still for `quiet` s in a row: looked at every JACK_LIVE_SLEEP_STEP s, a counter that moved starts that disk's
        // count anew — the filesystem still writes its log some 3 and 30 s after a delete (measured: XFS, Unraid 7.4, even
        // after `sync -f`); at most `max` s in all, then a disk not still is left (io). A run due meanwhile ends the wait.
        $t0 = ($h['mono'])();
        $last = $since = [];
        foreach ($awake as $name => $d) {
            $last[$name] = ($h['stat'])((string) $d['device']);
            $since[$name] = $t0;
        }
        $stopped = false;
        while ($todo) {
            $now = ($h['mono'])();
            if (!array_filter($since, fn (int $s): bool => $now - $s < (int) $h['quiet']) || $now - $t0 >= (int) $h['max']) {
                break;
            }
            if (($h['stop'])()) {
                $stopped = true;
                break;
            }
            ($h['sleep'])(JACK_LIVE_SLEEP_STEP);
            $now = ($h['mono'])();
            foreach ($awake as $name => $d) {
                $st = ($h['stat'])((string) $d['device']);
                if ($st === null || $last[$name] === null || $st[0] !== $last[$name][0] || $st[1] !== $last[$name][1] || $st[2] !== 0) {
                    $since[$name] = $now;
                }
                $last[$name] = $st;
            }
            // a disk asleep at the start that woke since: in the set from now on, its count of still seconds starts now
            // (the window goes on for it); this look is the last before the spin-down when the window ends next round
            foreach ($asleep !== null ? $wake(jackLiveSleepIni(($h['disks'])())) : [] as $name => $d) {
                $enlist($name, $d);
                if (!isset($left[$name])) {
                    $todo[$name] = $d;
                }
                $last[$name] = ($h['stat'])((string) $d['device']);
                $since[$name] = $now;
            }
        }
        $end = ($h['mono'])();
        $still = array_map(fn (int $s): bool => $end - $s >= (int) $h['quiet'], $since);
        $why = !$todo ? null : ($stopped ? 'run' : $global());
        if ($why !== null) {
            $left += array_fill_keys(array_keys($todo), $why);
            $todo = [];
        }
        if ($todo) {
            $holds();               // asked again: a playback may have started meanwhile
        }
        foreach (array_keys($todo) as $name) {
            if (str_starts_with($name, 'disk') && !$still[$name]) {
                $left[$name] = 'io';
                unset($todo[$name]);
            }
        }
        // parity: only when it stayed still itself and every data disk of the set did
        $dataBusy = array_filter(array_keys($awake), fn (string $n): bool => str_starts_with($n, 'disk') && !$still[$n]);
        foreach (array_keys($todo) as $name) {
            if (str_starts_with($name, 'parity')) {
                $why = !$still[$name] ? 'io' : ($dataBusy ? 'data_busy' : null);
                if ($why !== null) {
                    $left[$name] = $why;
                    unset($todo[$name]);
                }
            }
        }
        // asleep by now (parity the delete never woke, or a disk Unraid spun down meanwhile): nothing to ask
        $nowIni = jackLiveSleepIni(($h['disks'])());
        foreach (array_keys($todo) as $name) {
            if (($nowIni[$name]['spundown'] ?? '0') === '1') {
                unset($todo[$name]);
            }
        }
        // data disks first, then parity (the order of $todo: the disks read, then parity, parity2; one woken late in its place)
        $order = jackLiveSleepOrder(array_keys($targets), $woke !== []);
        uksort($todo, fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
        $asked = [];
        $called = [];
        foreach (array_keys($todo) as $name) {
            if (($h['spindown'])($name) === 0) {
                $asked[] = $name;
                $called[] = $name;
            } else {
                $left[$name] = 'emcmd';
            }
        }
        // what Unraid says afterwards: spun down — or not (it didn't, or the disk can't)
        $t1 = ($h['mono'])();
        while ($asked) {
            $ini = jackLiveSleepIni(($h['disks'])());
            foreach ($asked as $i => $name) {
                if (($ini[$name]['spundown'] ?? '0') === '1') {
                    $slept[] = $name;
                    unset($asked[$i]);
                }
            }
            if (!$asked || ($h['mono'])() - $t1 >= (int) $h['settle']) {
                break;
            }
            ($h['sleep'])(1);
        }
        foreach ($asked as $name) {
            $left[$name] = 'emcmd';
        }
    }
    $order = jackLiveSleepOrder(array_keys($targets), $woke !== []);
    usort($slept, fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
    uksort($left, fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
    natsort($woke);
    $result = $slept ? ($left ? 'partly' : 'slept') : ($left && !array_diff($left, ['never']) ? 'never' : ($left ? 'busy' : 'slept'));
    // asked: the disks Unraid was asked to spin down (emcmd answered) — whether they slept or not
    return ['result' => $result, 'disks' => $slept] + ($left ? ['why' => reset($left), 'left' => $left] : []) + ($called ? ['asked' => $called] : [])
        + ($woke ? ['woke' => array_values($woke)] : []);
}

/**
 * The order the set is put to sleep and named in: data disks first (as read; with disks added for having woken, in their
 * natural order disk1 … disk10), then parity, parity2 — a position for each name
 *
 * @param list<string> $names
 * @return array<string, int>
 */
function jackLiveSleepOrder(array $names, bool $natural): array
{
    $data = array_values(array_filter($names, fn (string $n): bool => !str_starts_with($n, 'parity')));
    if ($natural) {
        natsort($data);
    }
    $parity = array_values(array_filter($names, fn (string $n): bool => str_starts_with($n, 'parity')));
    sort($parity);
    return array_flip([...array_values($data), ...$parity]);
}

/** A disk's name in a log line: disk2, parity, parity2 */
function jackLiveSleepNames(array $names): string
{
    return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : (string) ($names[0] ?? '');
}

/** The log's words for why a disk stays awake */
function jackLiveSleepWhyText(string $why): string
{
    return [
        'array_playback' => 'the playback still reads the array copy', 'array' => 'the array is not started',
        'parity_check' => 'a parity check or rebuild is running', 'mover' => 'Unraid\'s mover is at work', 'run' => 'another run is at work',
        'playback' => 'another playback reads it', 'open' => 'a file on it is open', 'io' => 'it was not still for ' . JACK_LIVE_SLEEP_QUIET . ' s in a row within ' . JACK_LIVE_SLEEP_MAX . ' s',
        'data_busy' => 'a data disk is still in use', 'never' => 'its spin-down delay is Never', 'emcmd' => 'Unraid did not spin it down',
    ][$why] ?? $why;
}

/** The outcome in one log line (after «Jack Streamer: »); $what: whose (the live fetch, or «run» after a regular run) */
function jackLiveSleepLog(array $r, string $what = 'live'): string
{
    $parts = [];
    if ($r['disks']) {
        $parts[] = jackLiveSleepNames($r['disks']) . ' put to sleep';
    }
    $by = [];
    foreach ($r['left'] ?? [] as $name => $why) {
        $by[$why][] = $name;
    }
    foreach ($by as $why => $names) {
        $parts[] = jackLiveSleepNames($names) . ' left awake: ' . jackLiveSleepWhyText($why);
    }
    return "$what — " . ($parts ? implode('; ', $parts) : 'disk and parity asleep already');
}

/**
 * Whether Unraid writes the array with reconstruct write («Turbo Write»): ⟦Tunable (md_write_method)⟧ in var.ini set to `1`
 * (reconstruct write) — only then. `0` read/modify/write; `auto` (Unraid's default) and a missing key are not: Unraid 7.4.0's
 * own help says «Auto selects read/modify/write», its md driver held md_write_method=0 under auto (Tower, `mdcmd dump`,
 * 2026-12-11), and putting to sleep a disk someone else woke is worse than leaving it to Unraid's timer (coordinator 2026-12-11).
 */
function jackLiveTurbo(array $var): bool
{
    return trim((string) ($var['md_write_method'] ?? '')) === '1';
}

/**
 * The array as a live fetch finds it (2026-12-11): {asleep: the data disks asleep (jackRunSleepAsleep(); null: disks.ini not
 * readable), turbo: jackLiveTurbo()} — kept for the sleep afterwards. $disks, $var (the tests): disks.ini's and var.ini's readers.
 */
function jackLiveSleepStart(?callable $disks = null, ?callable $var = null): array
{
    return ['asleep' => jackRunSleepAsleep($disks), 'turbo' => jackLiveTurbo(($var ?? jackLiveSleepHost()['var'])())];
}

/**
 * The data disks asleep at a start ($asleep, jackRunSleepAsleep()) and awake now ($now: disks.ini by name) — woken meanwhile,
 * whatever read them. One awake at the start is never among them.
 *
 * @return list<string>
 */
function jackSleepWoke(?array $asleep, array $now): array
{
    return array_values(array_filter(is_array($asleep) ? $asleep : [], fn ($n): bool => is_string($n)
        && preg_match('/^disk\d{1,3}$/D', $n) === 1 && is_array($now[$n] ?? null) && ($now[$n]['spundown'] ?? '0') !== '1'));
}

/**
 * After a fetch that is done (the playing file and the rest): `live_sleep` off (or the switch off) → off; the playback
 * still reading the array copy → busy (array_playback), nothing looked at; else jackLiveSleep() for the disks read from
 * (the fetch's `disks`, else the playing file's) and parity — logged in one line. $h: jackLiveSleepHost()'s stand-ins.
 * $start (jackLiveSleepStart(), taken when the fetch began): with reconstruct write then (jackLiveTurbo()) the data
 * disks asleep at the start and awake now go with them (`woke`) — the same checks; without it nothing more (2026-12-11).
 */
function jackLiveSleepAfter(array $ask, array $got, array $switched, array $live, ?array $settings, string $dir, string $runDir, array $h = [], ?array $start = null): array
{
    if (empty($live['sleep'])) {
        return ['result' => 'off', 'disks' => []];
    }
    if (($switched['plays'] ?? null) !== 'pool' && ($switched['result'] ?? null) !== 'not_needed') {
        $r = ['result' => 'busy', 'disks' => [], 'why' => 'array_playback'];
        logLine('Jack Streamer: live — disk and parity left awake: ' . jackLiveSleepWhyText('array_playback'));
        return $r;
    }
    $read = is_array($got['disks'] ?? null) && $got['disks'] ? array_values(array_filter($got['disks'], 'is_string')) : [$ask['disk']];
    $host = jackLiveSleepHost($h + [
        'plays' => fn (): ?array => jackLiveSleepPlays($settings, $dir),
        // a run waits for the fetch (its hold), or asked it to stop: the window ends at once, nothing is put to sleep
        'stop'  => fn (): bool => is_file("$runDir/" . JACK_LIVE_STOP) || jackLiveHolder($runDir) !== null,
    ]);
    // reconstruct write: the deletes read every other data disk — the ones asleep when the fetch began and awake when the
    // spin-down is asked go too (jackLiveSleep() looks through the window: they wake seconds after the fetch, 2026-12-12);
    // only as set when the fetch began: switched on meanwhile, the deletes didn't wake them — someone else did (review 2026-12-12)
    $asleep = is_array($start['asleep'] ?? null) && ($start['turbo'] ?? null) === true ? $start['asleep'] : null;
    $r = jackLiveSleep($read, true, $host, $asleep);
    $woke = $r['woke'] ?? [];
    logLine('Jack Streamer: ' . jackLiveSleepLog($r) . ($woke ? ' (reconstruct write: ' . jackLiveSleepNames($woke) . ' asleep when the fetch began, woken since)' : ''));
    return $r;
}

// ===================================================================== after a regular run: the disks to sleep (1.97.4)

/*
 * «Afterwards put the disks to sleep» after a regular run (`run_sleep`, the owner 2026-12-05 — like the live switch's
 * `live_sleep`, ON unless a real false): once a real run that moved something has finished (his run list says so first;
 * the joint run: once the whole joint run has), the array disks it read from or wrote to, and parity when it changed the
 * array, go to sleep through jackLiveSleep() — every guard of the live fetch's (already asleep, the spin-down delay «Never»,
 * a file open, another playback, a mover or another run at work, the window of JACK_LIVE_SLEEP_QUIET s; only array data
 * disks and parity, never a pool, the flash or an SSD). Not after a dry run, a stop, a failure. A live fetch beginning
 * meanwhile, or a run waiting for its turn, ends the wait at once (nothing put to sleep). The outcome on his run's entry
 * (`sleep`, the live entries' shape). Never holds the run open or turns it red: it runs after the run is recorded.
 */

const JACK_RUN_SLEEP_HER_LOOK = 2000;    // files Ms. Moverelli moved to the array in one step of the joint run whose disk is asked, at most

/** `run_sleep`: ON unless a real false (an older settings file: on) */
function jackRunSleepOn(?array $settings): bool
{
    return ($settings['run_sleep'] ?? null) !== false;
}

/**
 * What a run leaves for the sleep, pure: a real run (`run`, exit 0, result ok) — {disks: the array disks it read from or wrote
 * to (Unraid's «diskN»), parity: it changed the array, unknown: a disk not known}; else null (a dry run, a stop, a failure).
 * A run that moved nothing leaves one too (owner 2026-12-05: its lookups woke four disks): no disks, no parity — the disks it
 * woke (`asleep`, jackRunSleep()) go to sleep; nothing woken: no sleep step at all.
 */
function jackRunSleepDue(string $mode, int $exit, array $status): ?array
{
    if ($mode !== 'run' || $exit !== 0 || ($status['result'] ?? null) !== 'ok') {
        return null;
    }
    $n = fn (string $k, string $f): int => is_array($status[$k] ?? null) && is_int($status[$k][$f] ?? null) ? max(0, $status[$k][$f]) : 0;
    if ($n('fill', 'done') + $n('cleanup', 'done') + $n('themes', 'fetched') === 0) {
        return ['disks' => [], 'parity' => false, 'unknown' => false];
    }
    $a = is_array($status['array'] ?? null) ? $status['array'] : [];
    $disks = array_values(array_unique(array_filter(is_array($a['disks'] ?? null) ? $a['disks'] : [], fn ($d): bool => is_string($d) && preg_match('/^disk\d{1,3}$/D', $d) === 1)));
    return ['disks' => $disks, 'parity' => ($a['changed'] ?? null) === true, 'unknown' => ($a['unknown'] ?? null) === true];
}

/** Two dues together (the joint run: his give-back step and his fill step) */
function jackRunSleepMerge(?array $a, ?array $b): ?array
{
    if ($a === null || $b === null) {
        return $a ?? $b;
    }
    $disks = array_values(array_unique([...$a['disks'], ...$b['disks']]));
    natsort($disks);
    return ['disks' => array_values($disks), 'parity' => $a['parity'] || $b['parity'], 'unknown' => $a['unknown'] || $b['unknown']];
}

/**
 * The array data disks asleep right now — Unraid's disks.ini `spundown` (no disk asked): taken at the run's start (his own
 * run: once his hold is his; the joint run: its start, jackRunSleepNightStart()). A disk asleep then and awake when the sleep
 * step comes was woken by the run, whatever read it (owner 2026-12-05: no lookup path ever missed) — jackRunSleep() adds it.
 * null: disks.ini not readable (nothing added).
 *
 * @return ?list<string>
 */
function jackRunSleepAsleep(?callable $disks = null): ?array
{
    try {
        $ini = jackLiveSleepIni(($disks ?? fn (): array => is_readable(disksIniFile()) ? readCfg(disksIniFile(), true) : [])());
    } catch (Throwable) {
        return null;
    }
    if ($ini === []) {
        return null;
    }
    $out = [];
    foreach ($ini as $name => $d) {
        if (preg_match('/^disk\d{1,3}$/D', (string) $name) && ($d['type'] ?? '') === 'Data' && ($d['spundown'] ?? '0') === '1') {
            $out[] = (string) $name;
        }
    }
    natsort($out);
    return array_values($out);
}

/**
 * The sleep after a regular run: `run_sleep` off → off; else jackLiveSleep() for the due's disks and parity — the same
 * guards, plus: a live fetch at work counts as another run (it reads the array), and one beginning meanwhile or a run waiting
 * for its turn ends the window. Logged in one line. $h: jackLiveSleepHost()'s stand-ins (and `fetch`: is a live fetch at work).
 */
function jackRunSleep(array $due, ?array $settings, string $dir = JACK_DATA, string $runDir = RUN_DIR, array $h = []): array
{
    // nothing used, nothing to look at for woken disks, parity not due: no sleep step (`none`, kept off his run's entry)
    if ($due['disks'] === [] && !$due['parity'] && !is_array($due['asleep'] ?? null)) {
        return ['result' => 'none', 'disks' => []];
    }
    if (!jackRunSleepOn($settings)) {
        return ['result' => 'off', 'disks' => []];
    }
    $fetch = $h['fetch'] ?? fn (): bool => jackLiveRunning($runDir) || jackLiveHolder($runDir) !== null;
    unset($h['fetch']);
    $busy = $h['busy'] ?? fn (): ?string => jackLiveSleepBusy();
    $host = jackLiveSleepHost(['busy' => fn (): ?string => $fetch() ? 'run' : $busy(),
        'stop' => $h['stop'] ?? $fetch, 'plays' => $h['plays'] ?? fn (): ?array => jackLiveSleepPlays($settings, $dir)] + $h);
    // `asleep` (the run's start, jackRunSleepAsleep()): a data disk asleep then and awake when the spin-down is asked — woken by
    // the run, whatever read it, also one its deletes wake seconds later (reconstruct write, 2026-12-12) — goes with the disks
    // it used (jackLiveSleep() looks through the window); one awake before and not used stays as it is (something else woke it)
    $asleep = is_array($due['asleep'] ?? null) ? $due['asleep'] : null;
    $read = $due['disks'];
    natsort($read);
    if ($read === [] && !$due['parity'] && jackSleepWoke($asleep, jackLiveSleepIni(($host['disks'])())) === []) {
        return ['result' => 'none', 'disks' => []];     // a run that used no disk and woke none: no sleep step
    }
    $r = jackLiveSleep(array_values($read), $due['parity'], $host, $asleep);
    unset($r['woke']);                                  // his run's entry as before: the disks it woke are among `disks`
    logLine('Jack Streamer: ' . jackLiveSleepLog($r, 'after his run'));
    return $r;
}

/** The outcome onto his run's entry (tool, mode, started) — under his history's lock; an entry gone meanwhile: nothing */
function jackRememberSet(string $tool, string $mode, int $started, array $more, string $dir = JACK_DATA): void
{
    $lock = @fopen("$dir/office-history.lock", 'c');
    if (!$lock) {
        return;
    }
    flock($lock, LOCK_EX);
    $runs = jackHistory($dir);
    foreach ($runs as $i => $r) {
        if (is_array($r) && ($r['tool'] ?? null) === $tool && ($r['mode'] ?? null) === $mode && ($r['started'] ?? null) === $started) {
            $runs[$i] = $more + $r;
            writeAtomic("$dir/office-history.json", jsonEncode(['runs' => $runs]), 0600, 0, 0);
            break;
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * After a run of his: the due kept by jackJobRun() — on its own at once (the run is recorded and his hold let go); inside
 * the joint run (`$night`) added up until the joint run has finished (jackRunSleepNight()). Never throws: the run's exit
 * stands whatever happens here.
 */
function jackRunSleepAfterJob(bool $night, array $o = [], ?array $asleep = null): void
{
    $due = $GLOBALS['jackRunSleepDue'] ?? null;
    $GLOBALS['jackRunSleepDue'] = null;
    if (!is_array($due)) {
        return;
    }
    if ($night) {
        $GLOBALS['jackRunSleepNight'] = ['due' => jackRunSleepMerge($GLOBALS['jackRunSleepNight']['due'] ?? null, $due['due']), 'entry' => $due['entry']];
        return;
    }
    if (is_array($due['due'])) {
        // his own run: the disks asleep at its start (jackJob()) — one the run woke goes to sleep with the rest
        jackRunSleepNow($asleep !== null ? ['due' => $due['due'] + ['asleep' => $asleep]] + $due : $due, $o);
    }
}

/** The joint run begins (nightrun.php, once a live fetch it waited for is done): the disks asleep now (jackRunSleepAsleep()) */
function jackRunSleepNightStart(?callable $disks = null): void
{
    $GLOBALS['jackRunSleepNight'] = null;
    $GLOBALS['jackRunSleepNightAsleep'] = jackRunSleepAsleep($disks);
}

/**
 * Ms. Moverelli's part of the joint run (nightrun.php, right after each of her real steps while he takes part — before his
 * fill could take a file back to the pool): the array disks her moves used, added to the joint run's due
 * (jackRunSleepMerge()). Each file she moved to the array is asked where it lies now (jackLiveDisk(): system.LOCATION through
 * /mnt/user, at most JACK_RUN_SLEEP_HER_LOOK; beyond, or one not answered: not known), the array disks she moved from are
 * taken as named; parity with them (she changed the array). $moved: moverelliMoved(). `run_sleep` off: nothing asked.
 * The sleep itself only once the joint run has finished, onto his step's entry — a night without a real step of his: none.
 * Never throws. $o (the tests): settings, run (getfattr's stand-in).
 */
function jackRunSleepHer(array $moved, string $userPath, array $o = []): void
{
    try {
        $names = is_array($moved['names'] ?? null) ? $moved['names'] : [];
        $from = is_array($moved['from'] ?? null) ? $moved['from'] : [];
        $unknown = ($moved['cut'] ?? false) === true;
        if ($names === [] && $from === [] && !$unknown) {
            return;
        }
        if (!jackRunSleepOn(array_key_exists('settings', $o) ? $o['settings'] : jackReadSettings())) {
            return;
        }
        $disks = [];
        foreach (array_values($from) as $d) {
            if (is_string($d) && preg_match('/^disk\d{1,3}$/D', $d)) {
                $disks[$d] = true;
            }
        }
        foreach (array_values($names) as $i => $name) {
            if ($i >= JACK_RUN_SLEEP_HER_LOOK) {
                $unknown = true;
                break;
            }
            $d = is_string($name) ? jackLiveDisk(['user_path' => $userPath], $name, $o['run'] ?? null) : null;
            if ($d === null) {
                $unknown = true;
            } else {
                $disks[$d] = true;
            }
        }
        $disks = array_map('strval', array_keys($disks));
        natsort($disks);
        $GLOBALS['jackRunSleepNight'] = ['due' => jackRunSleepMerge($GLOBALS['jackRunSleepNight']['due'] ?? null,
            ['disks' => array_values($disks), 'parity' => true, 'unknown' => $unknown]), 'entry' => $GLOBALS['jackRunSleepNight']['entry'] ?? null];
    } catch (Throwable $e) {
        logLine("Jack Streamer: Ms. Moverelli's disks of the joint run not known ({$e->getMessage()})");
    }
}

/**
 * The joint run has finished (nightrun.php, after its lock): its due (his steps' and Ms. Moverelli's, jackRunSleepHer()) onto
 * his last real step's entry — only when it ended ok or with errors (never stopped), and only with a real step of his
 */
function jackRunSleepNight(?string $result, array $o = []): void
{
    $due = $GLOBALS['jackRunSleepNight'] ?? null;
    $asleep = $GLOBALS['jackRunSleepNightAsleep'] ?? null;
    $GLOBALS['jackRunSleepNight'] = $GLOBALS['jackRunSleepNightAsleep'] = null;
    if (is_array($due) && is_array($due['due'] ?? null) && is_array($due['entry'] ?? null) && in_array($result, ['ok', 'errors', 'missed'], true)) {
        // the disks asleep at the joint run's start (jackRunSleepNightStart()): one it woke goes to sleep with the rest
        jackRunSleepNow(is_array($asleep) ? ['due' => $due['due'] + ['asleep' => $asleep]] + $due : $due, $o);
    }
}

/** The sleep for a due {due, entry: {tool, mode, started}} and its outcome on the run's entry; $o (the tests): settings, dir, run_dir, host, sleep */
function jackRunSleepNow(array $due, array $o = []): void
{
    $dir = $o['dir'] ?? JACK_DATA;
    try {
        $settings = array_key_exists('settings', $o) ? $o['settings'] : jackReadSettings($dir);
        $r = ($o['sleep'] ?? fn (array $d, ?array $s): array => jackRunSleep($d, $s, $dir, $o['run_dir'] ?? RUN_DIR, $o['host'] ?? []))($due['due'], $settings);
        if (($r['result'] ?? null) === 'none') {
            return;                 // no sleep step: nothing used, nothing woken — his run's entry as it was
        }
        $e = $due['entry'];
        jackRememberSet($e['tool'], $e['mode'], $e['started'], ['sleep' => $r + ($due['due']['unknown'] ? ['unknown' => true] : [])], $dir);
    } catch (Throwable $e) {
        logLine("Jack Streamer: after his run — the disks not put to sleep ({$e->getMessage()})");
    }
}

// ===================================================================== his page

/** For his state: the three settings, a fetch at work, what he fetched (newest first), gdb's state (jack-gdb.php) */
function jackLiveState(?array $settings, string $dir = JACK_DATA): array
{
    return jackLiveSettings($settings) + ['running' => jackLiveRunning(), 'entries' => jackLiveEntries($dir), 'gdb_status' => jackGdbPage()];
}
