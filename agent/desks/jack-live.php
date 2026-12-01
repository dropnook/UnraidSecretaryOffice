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
