<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's operating table while the array isn't started — the web side's small part.
 *
 * He operates only with the array stopped, and then there is no data folder, no agent and no mailbox. The night shift keeps his page's state in RAM meanwhile (agent/desks/hippocrash-op.php):
 *
 *   officeHippoStopped()      that state, while it is fresh: the «array stopped» notice gets a line with the way there (agentInfo()'s `still`), his page this one tab
 *   officeHippoStoppedAsk()   a click: look at the disks, write a table back, take it back. The web side never touches the host: it only leaves the wish in his RAM folder (ask.json), the night shift takes it within a second and
 *                             checks it anew — every word of it, the disk and the server. Nobody took it: it is taken away again, and the page says so
 */

const HIPPO_STOPPED_FRESH = 30;         // seconds: a state older than this is no night shift at work (it writes every few seconds)
const HIPPO_STOPPED_WAIT  = 6.0;        // seconds a wish lies there at most
const HIPPO_STOPPED_ACTIONS = ['hippocrash.op_look' => 'look', 'hippocrash.op_write' => 'write', 'hippocrash.op_undo' => 'undo'];

/** His operating table's state, null: the array is started, he doesn't work here, or nobody keeps watch */
function officeHippoStopped(?array $agent = null, ?string $run = null, ?int $now = null): ?array
{
    $agent ??= agentInfo();
    if (!empty($agent['running']) || !is_array($agent['no_data'] ?? null) || ($agent['no_data']['array'] ?? '') === 'Started') {
        return null;
    }
    $file = ($run ?? officeRunDir()) . '/hippocrash-op/state.json';
    clearstatcache(true, $file);
    $s = is_link($file) ? null : officeReadJson($file);
    if (!is_array($s) || !is_int($s['time'] ?? null) || !is_array($s['disks'] ?? null) || abs(($now ?? time()) - $s['time']) > HIPPO_STOPPED_FRESH) {
        return null;
    }
    // a click he hasn't taken yet, or has just taken: that state was written before it, and nothing in it is a yes any more
    foreach (($s['job'] ?? null) === null ? ['ask', 'step'] : [] as $what) {
        clearstatcache(true, dirname($file) . "/$what.json");
        $x = is_link(dirname($file) . "/$what.json") ? null : officeReadJson(dirname($file) . "/$what.json");
        if (is_array($x) && is_int($x['at'] ?? null) && $x['at'] >= $s['time'] - ($what === 'ask' ? HIPPO_STOPPED_FRESH : 0)) {
            return ['job' => ['do' => (string) ($x['do'] ?? ''), 'step' => 'begin', 'name' => (string) ($x['name'] ?? $x['disk'] ?? ''), 'at' => $x['at']], 'begin' => ['do' => 'wait']] + $s;
        }
    }
    return $s;
}

/**
 * What the «array stopped» notice says of him, by the one answer his page gives to «may the array be started» (agent: hippoMayStart()). works, looks: he is at it, nobody starts the array now · waits: a disk comes first · restart: the server,
 * once · unsure: what he says has to be read before the start · look: nobody has looked yet, and nothing was wrong before · null: nothing speaks against it. An answer that isn't known here is no yes
 */
function officeHippoStoppedNotice(array $s): ?string
{
    if (($s['job'] ?? null) !== null) {
        return ($s['job']['do'] ?? '') === 'look' ? 'looks' : 'works';
    }
    $b = (array) ($s['begin'] ?? []);
    return match ($b['do'] ?? 'look') {
        'look' => isset($b['name']) ? 'waits' : 'look',
        'missing', 'first', 'ask', 'new', 'later' => 'waits',
        'restart' => 'restart',
        'settle' => 'works',            // Unraid is still reading anew what he has just written
        'wait' => null,                 // (without a job: the array starts or stops)
        'start' => [...($b['pools'] ?? []), ...($b['none'] ?? [])] === [] ? null : 'unsure',
        default => 'unsure',
    };
}

/** … as the notice draws it (core.js stillLines()): what he says goes first, for a disk may have been somewhere else meanwhile. `stop`: he speaks against the start, or can't tell yet: then nobody reads there what comes back once the array runs */
function officeHippoStoppedLine(array $s): array
{
    $state = officeHippoStoppedNotice($s);
    return ['desk' => 'hippocrash', 'page' => 'table'] + ($state === null ? [] : ['state' => $state, 'first' => true])
        + (in_array($state, ['works', 'looks', 'waits', 'restart'], true) ? ['stop' => true] : []);
}

/** What apiState() answers for him then: his page knows by `stopped` that the operating table is all there is */
function officeHippoStoppedState(array $agent, ?string $run = null): ?array
{
    $s = officeHippoStopped($agent, $run);
    return $s === null ? null : ['ok' => true, 'agent' => $agent, 'state' => ['v' => 1, 'time' => $s['time'], 'stopped' => true, 'op' => $s], 'age' => max(0, time() - $s['time']), 'stale' => false, 'refreshing' => false, 'refresh_after' => 30];
}

/** A click on his operating table: into RAM, a new 0600 file renamed into place, only into a real folder of root's own (never made here, never through a link) */
function officeHippoStoppedAsk(string $action, array $data, ?array $agent = null, ?string $run = null, float $wait = HIPPO_STOPPED_WAIT): array
{
    $no = fn (string $key): array => ['ok' => false, 'error' => ['key' => $key, 'params' => []]];
    $agent ??= agentInfo();
    $s = officeHippoStopped($agent, $run);
    if ($s === null) {
        return $no(empty($agent['running']) && ($agent['no_data']['array'] ?? '') !== 'Started' ? 'op_nobody' : 'op_array');
    }
    if (($s['job'] ?? null) !== null) {
        return $no('op_busy');
    }
    $do = HIPPO_STOPPED_ACTIONS[$action];
    $ask = ['v' => 1, 'at' => time(), 'do' => $do];
    foreach (['look' => [], 'write' => ['disk', 'id', 'seen'], 'undo' => ['op']][$do] as $k) {
        if (!is_string($data[$k] ?? null) || $data[$k] === '' || strlen($data[$k]) > 200) {
            return $no('bad_request');
        }
        $ask[$k] = $data[$k];
    }
    $dir = ($run ?? officeRunDir()) . '/hippocrash-op';
    clearstatcache(true, $dir);
    $st = @lstat($dir);
    $me = function_exists('posix_geteuid') ? posix_geteuid() : -1;
    if (!$st || ($st['mode'] & 0170000) !== 0040000 || ($st['mode'] & 0077) !== 0 || $st['uid'] !== $me) {
        return $no('op_nobody');
    }
    $tmp = "$dir/." . bin2hex(random_bytes(8)) . '.tmp';
    $old = umask(0177);
    $f = @fopen($tmp, 'x');
    umask($old);
    $text = (string) json_encode($ask, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ok = $f !== false && @fwrite($f, $text) === strlen($text);
    $ok = $f !== false && fclose($f) && $ok && @rename($tmp, "$dir/ask.json");
    if (!$ok) {
        @unlink($tmp);
        return $no('op_nobody');
    }
    for ($until = hrtime(true) + $wait * 1e9; hrtime(true) < $until; usleep(100000)) {
        clearstatcache(true, "$dir/ask.json");
        if (@lstat("$dir/ask.json") === false) {
            return ['ok' => true];
        }
    }
    return @unlink("$dir/ask.json") ? $no('op_nobody') : ['ok' => true];          // taken in the last moment after all
}
