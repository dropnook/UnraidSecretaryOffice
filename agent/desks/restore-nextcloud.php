<?php
/**
 * Mr. Restori, a Nextcloud that came back in maintenance mode (2.0.1, F17 and F36). The engine switches the mode on before its
 * snapshots, so a restored config.php has it on. The restore's own step switches it off — but on a new server, or when the app
 * was gone, the container isn't there yet: the user makes it from its template afterwards, and nothing kept the promise «I
 * switch it off once its container runs». Now the step stays open in the restore's journal: his tick sees the container run,
 * a short job of its own asks Nextcloud (`occ status`) and switches the mode off. A Nextcloud whose program is newer than its
 * data wants `occ upgrade` first: said with the command, never done for the user. Nothing open: nothing is read, nothing runs.
 */
declare(strict_types=1);

const RSN_OPEN   = ['nc_not_running', 'nc_maintenance_failed', 'nc_upgrade'];     // the step's notes that leave it open
const RSN_FOR    = 7 * 86400;       // so long after the restore; then only the command stands there
const RSN_EVERY  = 60;              // seconds between two looks …
const RSN_QUICK  = 15;              // … the first ones; after these every RSN_SLOW
const RSN_SLOW   = 600;
const RSN_START  = 600;             // an image's start script may copy a new version and upgrade: so long it is left alone
const RSN_CHANGED = 10;             // the job's exit code when a journal got a word

/** The step's facts, checked: they come from a package and go into docker exec. Null: not in their shape */
function rsnFacts(array $s): ?array
{
    $f = ['container' => rsStr($s['container'] ?? ''), 'occ' => rsStr($s['occ'] ?? ''), 'user' => rsStr($s['user'] ?? '')];
    return preg_match(RS_NAME_PATTERN, $f['container']) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,31}$/D', $f['user'])
        && preg_match('#^(/[A-Za-z0-9_.-]+)+/occ$#D', $f['occ']) && !str_contains($f['occ'], '/..') && !str_contains($f['occ'], '/./') ? $f : null;
}

function rsnCommand(array $f, string $what): string
{
    return "docker exec -u {$f['user']} {$f['container']} php {$f['occ']} $what";
}

/**
 * The maintenance steps still open: of restores that ended in the last RSN_FOR seconds and weren't put back; per container only
 * the newest restore's word counts.
 *
 * @return list<array{id: string, at: int, step: int, note: string, container: string, occ: string, user: string, until: int}>
 */
function rsnOpen(?int $now = null): array
{
    $now ??= time();
    $out = $seen = [];
    foreach (rsJournals() as $r) {
        $ended = (int) ($r['finished'] ?? 0);
        if ($ended <= 0 || $ended < $now - RSN_FOR || !in_array($r['result'], ['ok', 'warnings', 'failed'], true) || $r['kind'] === 'putback'
            || in_array($r['putback']['result'] ?? '', ['ok', 'warnings', 'queued', 'running'], true)) {
            continue;
        }
        foreach ((array) (rsJournal($r['id'])['steps'] ?? []) as $i => $s) {
            if (($s['do'] ?? '') !== 'maintenance_off' || !in_array($s['state'] ?? '', ['ok', 'warning'], true) || ($f = rsnFacts($s)) === null || isset($seen[$f['container']])) {
                continue;
            }
            $seen[$f['container']] = true;
            if ($s['state'] === 'warning' && in_array($s['note'] ?? '', RSN_OPEN, true)) {
                $out[] = ['id' => $r['id'], 'at' => $ended, 'step' => $i, 'note' => (string) $s['note'], 'until' => $ended + RSN_FOR] + $f;
            }
        }
    }
    return $out;
}

/** What a look found goes into the restore's journal: the step's word, and its result once no step warns any more (a gap it knows of stays one) */
function rsnWrite(string $id, int $step, array $word): void
{
    $j = rsJournal($id);
    if (!$j || ($j['steps'][$step]['do'] ?? '') !== 'maintenance_off' || in_array($j['result'] ?? '', ['queued', 'running'], true)) {
        return;
    }
    unset($j['steps'][$step]['note'], $j['steps'][$step]['params'], $j['steps'][$step]['detail']);
    $j['steps'][$step] = $word + $j['steps'][$step];
    if ($j['result'] === 'warnings' && !array_filter($j['steps'], fn ($s) => in_array($s['state'] ?? '', ['warning', 'failed'], true)) && !rsGapKnown($j)) {
        $j['result'] = 'ok';
    }
    rsJournalWrite($j, (readJson(rsJobFile())['id'] ?? null) === $id);
}

/**
 * One look at one Nextcloud: null — nothing to say yet (its container doesn't run, starts, copies or upgrades; its database
 * doesn't answer; a backup run has the mode on) —, else the step's new word.
 */
function rsnLook(array $o, ?int $now = null): ?array
{
    $now ??= time();
    $docker = (string) ($GLOBALS['rs']['docker'] ?? 'docker');
    $ask = fn (array $args, int $wait = 60): array => run([$docker, ...$args], $wait);
    [$exit, $out] = $ask(['inspect', '-f', '{{.State.Running}} {{.State.StartedAt}}', $o['container']], 20);
    $f = explode(' ', trim($out), 2);
    if ($exit !== 0 || $f[0] !== 'true') {
        return null;
    }
    $young = $now - (int) strtotime($f[1] ?? '') < RSN_START;
    // the image's start script: copies a new version over the old one, then occ upgrade — never between them
    [$exit, $top] = $ask(['top', $o['container']], 20);
    if ($exit !== 0 || preg_match('#\bocc\s+(upgrade|maintenance:(install|repair))\b#', $top) || ($young && preg_match('#\brsync\b|/entrypoint\.sh\b#', $top))) {
        return null;
    }
    // the backup engine has it on right now (its own list), or a run is going on: its business
    $engine = fn (): bool => is_file(rsUbData() . '/state/maintenance') || flockHeld(rsUbData() . '/state/lock');
    if ($engine()) {
        return null;
    }
    $occ = ['exec', '-u', $o['user'], $o['container'], 'php', $o['occ']];
    $status = function () use ($ask, $occ): ?array {
        [$exit, $out] = $ask([...$occ, 'status', '--output=json']);
        $j = preg_match('/^\{.*\}\s*$/m', $out, $m) ? json_decode($m[0], true) : null;
        return is_array($j) && is_bool($j['maintenance'] ?? null) && ($exit === 0 || !empty($j['needsDbUpgrade'])) ? $j : null;
    };
    $st = $status();
    if ($st === null || ($st['installed'] ?? true) === false) {
        return null;
    }
    if (!empty($st['needsDbUpgrade'])) {
        return $young && $now - (int) strtotime($f[1] ?? '') < 120 ? null
            : ['state' => 'warning', 'note' => 'nc_upgrade', 'params' => ['container' => $o['container'], 'command' => rsnCommand($o, 'upgrade')]];
    }
    if ($st['maintenance'] === false) {
        return ['state' => 'ok', 'note' => 'nc_off_seen', 'params' => ['container' => $o['container'], 'when' => $now]];
    }
    if ($engine()) {
        return null;                        // … asked again: a run that started while Nextcloud answered has switched it on for its copy
    }
    [$exit, $text, $err] = $ask([...$occ, 'maintenance:mode', '--off'], 120);
    if ($exit === 0 && ($status()['maintenance'] ?? null) === false) {
        return ['state' => 'ok', 'note' => 'nc_off_later', 'params' => ['container' => $o['container'], 'when' => $now]];
    }
    return ['state' => 'warning', 'note' => 'nc_maintenance_failed', 'params' => ['container' => $o['container'], 'command' => rsnCommand($o, 'maintenance:mode --off')],
            'detail' => mb_substr(trim($err !== '' ? $err : $text), 0, 600)];
}

/** The job (php agent.php job restore-nextcloud): every open one looked at once */
function rsnJob(): int
{
    $changed = false;
    foreach (rsRunningJob() === null ? rsnOpen() : [] as $o) {
        $word = rsnLook($o);
        if ($word === null || ($word['state'] === 'warning' && $word['note'] === $o['note'])) {
            continue;
        }
        rsnWrite($o['id'], $o['step'], $word);
        logLine("Mr. Restori: Nextcloud {$o['container']}, brought back in maintenance mode: {$word['note']}");
        $changed = true;
    }
    return $changed ? RSN_CHANGED : 0;
}

/**
 * His tick: which are open is read at the agent's start and after a restore of his ended (the job file changed), never else.
 * One open and its container running: the job, as a child of the agent without a terminal or a folder in the pool.
 */
function rsnTick(): void
{
    $t = &$GLOBALS['rsNc'];
    $t ??= ['open' => null, 'job' => null, 'process' => null, 'next' => 0.0, 'tries' => 0];
    if (is_resource($t['process'])) {
        $st = proc_get_status($t['process']);
        if ($st['running']) {
            return;
        }
        proc_close($t['process']);
        $t['process'] = null;
        if ($st['exitcode'] === RSN_CHANGED) {
            $t['open'] = null;
            rsScan();
        }
    }
    $at = hrtime(true) / 1e9;
    if ($at < $t['next']) {
        return;
    }
    $t['next'] = $at + RSN_EVERY;
    clearstatcache(true, rsJobFile());
    $job = (int) @filemtime(rsJobFile());
    if ($t['open'] === null || $t['job'] !== $job) {
        $running = rsRunningJob() !== null;
        [$t['open'], $t['job'], $t['tries']] = [$running ? null : rsnOpen(), $job, 0];
    }
    $t['open'] = $t['open'] === null ? null : array_values(array_filter($t['open'], fn ($o) => $o['until'] > time()));
    if (!$t['open'] || !($GLOBALS['rs']['nc_hired'] ?? deskHired(...))('restore')) {
        return;
    }
    $here = houseContainersKnown() ?? [];
    if (!array_filter($t['open'], fn ($o) => !empty($here[$o['container']]['running']))) {
        $t['tries'] = 0;
        return;
    }
    if (++$t['tries'] > RSN_QUICK) {
        $t['next'] = $at + RSN_SLOW;
    }
    $p = proc_open([PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'restore-nextcloud'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    $t['process'] = is_resource($p) ? $p : null;
}
