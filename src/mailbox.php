<?php
declare(strict_types=1);

/*
 * Talking to the agent on the host.
 *
 * The web side never calls zfs, docker & co. itself, even though Unraid's
 * php-fpm runs as root: it leaves that to the agent. It drops a request
 * into data/mailbox/ (<id>.request) and rings the agent's doorbell (a FIFO
 * in its RAM folder: agentRing()); the agent picks the request up at once
 * (without the doorbell within ~150 ms) and puts <id>.response next to it.
 */

final class AgentAway extends RuntimeException {}
final class AgentBusy extends RuntimeException {}
/** The agent restarted (or stopped) while a request waited: what it hadn't answered is lost */
final class AgentRestarted extends RuntimeException {}

/**
 * Who is at work, and since when it gave a sign of life: the agent's heartbeat in RAM (agent.json in officeRunDir(),
 * touched every 20 seconds; agent/agent.php writeInfo()) — or its copy in the data folder, which an older agent (up to
 * 1.32) touched instead: the newer of the two counts (a deploy's first seconds, a downgrade).
 *
 * @return array{0: ?array, 1: int}  its content (null: unreadable) and its mtime (0: none)
 */
function agentRecord(): array
{
    $best = [null, 0];
    foreach ([officeRunDir() . '/agent.json', OFFICE_DATA . '/agent.json'] as $file) {
        clearstatcache(true, $file);
        $pulse = (int) @filemtime($file);
        if ($pulse > $best[1]) {
            $best = [officeReadJson($file), $pulse];
        }
    }
    return $best;
}

/** Is the agent alive? Its heartbeat is at most 70 s old (agentRecord()) and its mailbox there. */
function agentInfo(): array
{
    [$info, $pulse] = agentRecord();
    $info ??= [];
    $info['pulse'] = $pulse ?: null;
    $info['running'] = agentUp($info, $pulse) && is_dir(OFFICE_DATA . '/mailbox');
    if (!$info['running'] && !is_dir(OFFICE_DATA)) {
        // the data folder comes with the array: say why nobody answers
        $var = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
        $info['no_data'] = ['array' => (string) ($var['fsState'] ?? ''), 'dir' => OFFICE_DATA_USER];
        // the agent creates its folder only in an appdata that is there (agent.php makeDataDir()): say when it isn't
        $appdata = dirname(OFFICE_DATA_USER, 2);
        if (($var['fsState'] ?? '') === 'Started' && !is_dir($appdata)) {
            $info['no_data']['appdata'] = $appdata;
            // a fresh server (the agent's look in RAM, agent/lib/firsthome.php): the welcome and its «create»
            if (($home = officeHomeLook()) !== null && '/mnt/user/' . $home['share'] === $appdata) {
                $info['no_data']['home'] = $home;
            }
        }
    }
    unset($info['night']);
    if (!$info['running'] && ($night = officeNightShift()) !== null) {
        $info['night'] = $night;        // the array isn't started: the night watchman keeps watch from RAM and the flash
    }
    // 2026-11-22: what keeps working while the array isn't started — a line each in the page's notice (core.js
    // stillLines(): the desk's own string `<desk>.still`, a button for what it may be asked), from files in RAM only
    unset($info['still']);
    if (!$info['running'] && isset($info['no_data'])) {
        require_once __DIR__ . '/fanboy-stopped.php';
        $s = officeFanboyStopped($info);
        if ($s !== null && $s['handed_back']) {
            $info['still'] = [['desk' => $s['desk'], 'state' => 'back']];       // given back since: said, nothing to ask
        } elseif ($s !== null && $s['steers']) {
            // he steers: his sentence, and the one thing to ask of him meanwhile — the same words as on his Dashboard tile
            $info['still'] = [['desk' => $s['desk'], 'ask' => ['action' => 'hand_back', 'words' => 'dash.back']]];
        }
        // Dr. Hippocrash operates only now: his one page that opens without the data folder (core.js stillOpen())
        require_once __DIR__ . '/hippocrash-stopped.php';
        $s = officeHippoStopped($info);
        if ($s !== null) {
            // … at work: nobody starts the array now · another disk waits for him: nor then
            $state = ($s['job'] ?? null) !== null ? ($s['job']['do'] ?? '') === 'look' ? 'looks' : 'works' : (in_array($s['begin']['do'] ?? '', ['missing', 'first', 'ask'], true) || isset($s['begin']['name']) ? 'waits' : null);
            $info['still'][] = ['desk' => 'hippocrash', 'page' => 'table'] + ($state === null ? [] : ['state' => $state]);
        }
    }
    return $info;
}

/**
 * The agent's look at the missing share of the data folder (agent/lib/firsthome.php homeTick(), RAM) while it is new
 * (30 s — the agent looks every 5), only in exactly its shape; else null: {share, fresh, pool, missing: [{share,
 * fresh}], optional: [names], answer: null | {time, made} | {time, error}}.
 */
function officeHomeLook(?string $file = null): ?array
{
    $file ??= officeHomeLookFile();
    clearstatcache(true, $file);
    if (is_link($file) || (int) @filemtime($file) < time() - 30) {
        return null;
    }
    $j = officeReadJson($file);
    $name = '/^[A-Za-z][A-Za-z0-9._-]{0,39}$/D';
    $share = $j['share'] ?? null;
    if (!is_string($share) || !preg_match($name, $share) || !is_bool($j['fresh'] ?? null)
        || !(($j['pool'] ?? null) === null || (is_string($j['pool']) && preg_match('/^[a-z_][a-z0-9_~.-]{0,39}$/D', $j['pool'])))) {
        return null;
    }
    $missing = [];
    foreach (is_array($j['missing'] ?? null) ? array_slice($j['missing'], 0, 4) : [] as $m) {
        if (is_array($m) && is_string($m['share'] ?? null) && preg_match($name, $m['share']) && is_bool($m['fresh'] ?? null)) {
            $missing[] = ['share' => $m['share'], 'fresh' => $m['fresh']];
        }
    }
    if (!in_array($share, array_column($missing, 'share'), true)) {
        array_unshift($missing, ['share' => $share, 'fresh' => $j['fresh']]);
    }
    $optional = [];
    foreach (is_array($j['optional'] ?? null) ? array_slice($j['optional'], 0, 4) : [] as $o) {
        if (is_string($o) && preg_match($name, $o)) {
            $optional[] = $o;
        }
    }
    $a = is_array($j['answer'] ?? null) ? $j['answer'] : null;
    $answer = null;
    if ($a && ($a['made'] ?? null) === true) {
        $answer = ['made' => true];
    } elseif ($a && is_string($a['error']['key'] ?? null) && preg_match('/^home_[a-z_]{1,32}$/D', $a['error']['key'])) {
        $params = [];
        foreach (is_array($a['error']['params'] ?? null) ? $a['error']['params'] : [] as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z]{1,16}$/D', $k) && is_string($v)) {
                $params[$k] = mb_substr($v, 0, 200);
            }
        }
        $answer = ['error' => ['key' => $a['error']['key'], 'params' => $params]];
    }
    if ($answer !== null) {
        $answer['time'] = is_int($a['time'] ?? null) ? $a['time'] : 0;
    }
    return ['share' => $share, 'fresh' => $j['fresh'], 'pool' => $j['pool'] ?? null, 'missing' => $missing, 'optional' => $optional,
            'answer' => $answer];
}

/**
 * «Create appdata» on the welcome (core.js): exactly the shares the agent just found missing and never there — the data
 * folder's among them —, the array started. The agent's mailbox lies in that very share, so the click goes into the RAM
 * inbox (officeHomeRequestFile(), a new 0600 file, renamed into place) and the doorbell rings; the agent looks again and
 * asks Unraid (lib/firsthome.php homeTick()).
 */
function officeHomeAsk(array $data, ?string $varIni = null): array
{
    $shares = $data['shares'] ?? null;
    if (!is_array($shares) || !array_is_list($shares) || array_filter($shares, fn ($s) => !is_string($s))) {
        throw new OfficeProblem('bad_request', 400);
    }
    $home = officeHomeLook();
    $var = @parse_ini_file($varIni ?? '/var/local/emhttp/var.ini') ?: [];
    $fresh = $home === null ? [] : array_column(array_filter($home['missing'], fn ($m) => $m['fresh']), 'share');
    $want = array_values(array_unique($shares));
    sort($want);
    sort($fresh);
    if ($home === null || !$home['fresh'] || $want !== $fresh || ($var['fsState'] ?? '') !== 'Started') {
        return ['ok' => false, 'error' => ['key' => 'home_stale', 'params' => []], 'agent' => agentInfo()];
    }
    $share = $home['share'];
    $file = officeHomeRequestFile();
    $dir = dirname($file);
    @mkdir(dirname($dir), 0700, true);
    @mkdir($dir, 0700);
    clearstatcache(true, $dir);
    $st = @lstat($dir);
    $me = function_exists('posix_geteuid') ? posix_geteuid() : -1;
    if (!$st || ($st['mode'] & 0170000) !== 0040000 || ($st['mode'] & 0077) !== 0 || $st['uid'] !== $me) {
        return ['ok' => false, 'error' => ['key' => 'home_failed', 'params' => ['share' => $share, 'detail' => $dir]], 'agent' => agentInfo()];
    }
    $tmp = "$dir/." . bin2hex(random_bytes(8)) . '.tmp';
    $old = umask(0177);
    $f = @fopen($tmp, 'x');
    umask($old);
    $text = (string) json_encode(['shares' => $want, 'time' => time()]);
    $ok = $f !== false && @fwrite($f, $text) === strlen($text);
    $ok = $f !== false && fclose($f) && $ok && @rename($tmp, $file);
    if (!$ok) {
        @unlink($tmp);
        return ['ok' => false, 'error' => ['key' => 'home_failed', 'params' => ['share' => $share, 'detail' => $dir]], 'agent' => agentInfo()];
    }
    agentRing();            // at once; without the doorbell the agent finds it within 5 seconds
    return ['ok' => true, 'agent' => agentInfo()];
}

/**
 * The night watchman's night shift (`php agent.php nightshift`, while the array isn't started — agent/agent.php
 * nightShift(), watchmanNightRound()): on while the process that holds its lock (WATCH_NIGHT_LOCK, which carries its
 * pid) lives, and keeping watch once its first round wrote its state (WATCH_NIGHT_DIR/state.json: `night` with since,
 * rounds, new — what is new in the night and open). RAM only, nothing under /mnt. Never takes the lock itself: the
 * night shift's own non-blocking lock at its start must never meet a look from here.
 *
 * @return array{since: int, rounds: int, new: int, last: ?int}|null  null: off (no lock; its process ended, the lock stays
 *                                                                     behind; its pid now another process's) or no watch
 *                                                                     (no mirror, no round yet: no state)
 */
function officeNightShift(?string $run = null): ?array
{
    $run ??= officeRunDir();
    $pid = trim((string) @file_get_contents("$run/nightshift.lock", false, null, 0, 16));
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $pid) || !str_contains((string) @file_get_contents("/proc/$pid/cmdline", false, null, 0, 4096), "agent.php\0nightshift")) {
        return null;
    }
    $st = officeReadJson("$run/nightshift/state.json");
    $night = $st['night'] ?? null;
    if (!is_array($night) || (int) ($st['hired'] ?? 0) <= 0 || (int) ($night['since'] ?? 0) <= 0 || isset($night['until'])) {
        return null;
    }
    $last = (int) ($st['round']['time'] ?? 0);
    return ['since' => (int) $night['since'], 'rounds' => max(0, (int) ($night['rounds'] ?? 0)), 'new' => max(0, (int) ($night['new'] ?? 0)),
            'last' => $last > 0 ? $last : null];
}

/** How long a request waits for an agent the heartbeat calls away before it is taken back (agent_away): a restart after a
 *  code change, or agent.sh's supervisor starting it again, takes about a second */
const AGENT_AWAY_GRACE = 4.0;

/**
 * Is the agent at work by its heartbeat (agentRecord())? It said it runs and gave a sign of life within 70 s — the same
 * rule as agentInfo()'s `running`.
 */
function agentUp(?array $info, int $pulse): bool
{
    return !empty($info['running']) && $pulse > time() - 70;
}

function askAgent(string $action, array $data = [], float $wait = 20.0): array
{
    $mailbox = OFFICE_DATA . '/mailbox';
    if (!is_dir($mailbox) || !is_writable($mailbox)) {
        throw new AgentAway('mailbox_missing');
    }
    $id = bin2hex(random_bytes(16));
    $tmp = "$mailbox/.$id.tmp";
    $request = "$mailbox/$id.request";
    $response = "$mailbox/$id.response";

    // who will answer: the agent of the heartbeat (pid and start time) — read before the request is there
    $who = agentIdentity(agentRecord()[0]);
    $raw = json_encode(['action' => $action] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (@file_put_contents($tmp, $raw) === false || !@rename($tmp, $request)) {
        @unlink($tmp);
        throw new AgentAway('mailbox_write');
    }
    agentRing();

    // the answer: the agent starts at once, a state it has at hand is there in a few ms — looked for after 2, 4 and
    // 8 ms, then every 10 ms for the first two seconds, then every 50 ms (one stat each, on the pool directly for an
    // exclusive share)
    $start = microtime(true);
    $deadline = $start + $wait;
    $nextLook = $start + 0.5;
    $pause = 2000;
    while (($t = microtime(true)) < $deadline) {
        usleep($pause);
        $pause = $t - $start < 2 ? min(10000, $pause * 2) : 50000;
        clearstatcache();
        if (is_file($response)) {
            return agentAnswer($response);
        }
        if (microtime(true) < $nextLook) {
            continue;
        }
        // every half second: still the same agent? A new one empties the mailbox when it starts
        // (setUp()), a stopped one answers nothing more — what was waiting is lost
        $nextLook = microtime(true) + 0.5;
        [$info, $pulse] = agentRecord();
        $now = agentIdentity($info);
        if ($who !== null && $now !== null && !($now['id'] === $who['id'] && ($now['running'] || !$who['running']))) {
            clearstatcache();
            if (is_file($response)) {
                return agentAnswer($response);
            }
            if (is_file($request)) {
                if ($now['id'] !== $who['id'] && $now['running']) {
                    $who = $now;        // came after the new one emptied its mailbox (its heartbeat is written after that): it answers
                    continue;
                }
                if (!@unlink($request)) {
                    continue;           // taken this very moment: the next look decides
                }
            }
            throw new AgentRestarted('restarted');
        }
        // away (stopped, the array stopping, killed — its heartbeat says so or went stale): nobody will take the request.
        // After a short grace it is taken back and said at once, never a wait of up to ten minutes (a php-fpm worker each)
        if (microtime(true) - $start >= AGENT_AWAY_GRACE && !agentUp($info, $pulse)) {
            clearstatcache();
            if (is_file($response)) {
                return agentAnswer($response);
            }
            if (@unlink($request)) {
                throw new AgentAway('not_running');
            }
            // taken this very moment: it works on it after all — its answer is waited for
        }
    }
    if (@unlink($request)) {
        throw new AgentAway('not_picked_up');      // still there: nobody took it (taken, it is gone — unlink fails)
    }
    throw new AgentBusy('still_working');
}

/**
 * Rings the agent's doorbell after a request was dropped, so it looks at once instead of at its next round (≤ 150 ms):
 * one byte into the FIFO the agent made in its RAM folder (agent/agent.php doorbellOpen()). Of the agent's files the
 * web side writes that one only — never a signal, never a process. Only a FIFO of the web server's own user (root, like the
 * agent) that nobody else may open, never through a link (lstat, then the open handle's fstat: the same inode);
 * opened for reading and writing, so it never waits for a reader, and written non-blocking — no doorbell, no agent
 * reading it, a full one: nothing happens, the agent's next round finds the request as before.
 */
function agentRing(?string $bell = null): bool
{
    $bell ??= officeRunDir() . '/doorbell';
    clearstatcache(true, $bell);
    $st = @lstat($bell);
    $me = function_exists('posix_geteuid') ? posix_geteuid() : 0;
    if (!$st || ($st['mode'] & 0170000) !== 0010000 || $st['uid'] !== $me || ($st['mode'] & 0077)) {
        return false;
    }
    $h = @fopen($bell, 'r+');
    if (!$h) {
        return false;
    }
    $fs = @fstat($h);
    $ok = $fs && $fs['dev'] === $st['dev'] && $fs['ino'] === $st['ino'] && stream_set_blocking($h, false) && @fwrite($h, "\n") === 1;
    fclose($h);
    return $ok;
}

/**
 * Which agent process wrote the heartbeat — its pid and start time (a restart in place keeps the pid,
 * never the start time) — and whether it said it runs; null when it can't tell.
 *
 * @return array{id: string, running: bool}|null
 */
function agentIdentity(?array $info): ?array
{
    $pid = $info['pid'] ?? null;
    $started = $info['started'] ?? null;
    if (!is_int($pid) || !is_int($started) || $pid <= 1) {
        return null;
    }
    return ['id' => "$pid:$started", 'running' => !empty($info['running'])];
}

function agentAnswer(string $response): array
{
    $text = (string) @file_get_contents($response);
    @unlink($response);
    $answer = json_decode($text, true);
    if (!is_array($answer)) {
        throw new RuntimeException('unreadable answer from the agent');
    }
    return $answer;
}
