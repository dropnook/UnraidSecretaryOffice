<?php
declare(strict_types=1);

/*
 * Who works in the office.
 *
 * A fresh office has only the desks that are always there (desk.json
 * "always": true — the caretaker). He looks around and suggests whom to
 * hire; hiring shows a desk at the reception and in the tabs, firing hides
 * it again. The agent clears a fired desk away (agent/lib/letgo.php: its
 * settings, schedules, marks — snapshots and backup copies stay), so hiring
 * it again starts fresh; until then nothing of it starts on its own (deskHired()).
 * Only a let-go clicked here is cleared away, never «isn't hired»: office.fire leaves a note beside the list
 * (data/office/letgo-<desk>.json, officeLetGoNote() below), a hire takes it away.
 *
 * data/office/staff.json: {"hired": {"<desk>": <since>, …}, "order": ["<desk>", …]}
 *
 * "order" is the user's order of the staff (office.staff_order, «Change the order» at the reception): the
 * reception's cards, the tabs and the team lead's «The team» follow it, in every browser. The desks that are
 * always there (the team lead) come first and are never in it; desks it doesn't name follow the named ones in
 * desk.json's order (someone newly hired joins at the end); ids of desks that are gone count for nothing. No
 * "order": desk.json's order alone (officeStaffOrderOf()).
 *
 * A desk that went into another one (OFFICE_DESKS_MERGED) is replaced by that one in the list —
 * hired since the earlier of the two, in the order at the earlier place: written once by the agent's migration step
 * `staff-merged` (agent/lib/migrate.php, which uses officeStaffMerged() below), read so here until then.
 */

// desks that went into another one: old id => the desk that does their work now
// (the agent's STAFF_MERGED in agent/lib/house.php is the same, until its migration step rewrote the list)
const OFFICE_DESKS_MERGED = ['whereabouts' => 'cleanup', 'emby' => 'jack'];     // 2026-10: Ms. Whereabouts' work is Ms. Dustdevil's;
                                                                                 // 2026-10-14: Jack Streamer's desk id emby → jack

function officeStaffFile(): string
{
    return OFFICE_DATA . '/office/staff.json';
}

/**
 * staff.json as it is now, a desk that went into another one (OFFICE_DESKS_MERGED) read as that one — never written
 * here. Both exist on purpose: the agent's migration step `staff-merged` (agent/lib/migrate.php) rewrites the file once
 * at its start (the one place for migrations); this read covers the moment before that — right after an update until
 * the new agent has started, and whenever it can't (the array stopped: the night shift doesn't migrate) — so the page
 * works on the list as an older office left it. The web side never migrates (CLAUDE.md «Updates»).
 */
function officeStaff(): array
{
    $staff = officeReadJson(officeStaffFile()) ?? [];
    return officeStaffMerged($staff, officeDesks()) ?? $staff;
}

/** @return array<string, int>  desk => hired since (the always-there desks included) */
function officeHired(): array
{
    $hired = [];
    $staff = officeStaff();
    foreach ((array) ($staff['hired'] ?? []) as $id => $since) {
        if (is_string($id) && isset(officeDesks()[$id]) && !officeDesks()[$id]['training']) {
            $hired[$id] = (int) $since;
        }
    }
    foreach (officeDesks() as $id => $desk) {
        if ($desk['always']) {
            $hired[$id] ??= 0;
        }
    }
    return $hired;
}

function officeIsHired(string $desk): bool
{
    return isset(officeHired()[$desk]);
}

/** office.hire {desks: [...]} and office.fire {desk} */
function officeStaffAction(string $action, array $data): array
{
    $desks = officeDesks();
    $ids = $action === 'office.hire' ? ($data['desks'] ?? []) : (array_key_exists('desk', $data) ? [$data['desk']] : []);
    // only strings: anything else is refused, never cast or dropped quietly (QA 2026-10-08, finding 14)
    if (!is_array($ids) || count($ids) > OFFICE_ORDER_MAX || count(array_filter($ids, 'is_string')) !== count($ids)) {
        throw new OfficeProblem('bad_request', 400);
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) {
        throw new OfficeProblem('missing_field', 400, ['field' => 'desks']);
    }
    foreach ($ids as $id) {
        if (!isset($desks[$id])) {
            throw new OfficeProblem('unknown_desk', 400, ['desk' => $id]);
        }
        if ($desks[$id]['always']) {
            throw new OfficeProblem('always_there', 400, ['desk' => $id]);
        }
        if ($desks[$id]['training'] && $action === 'office.hire') {
            throw new OfficeProblem('in_training', 400, ['desk' => $id]);
        }
    }
    $file = officeStaffFile();
    $noted = [];
    try {
        officeStaffChange($file, function (array $staff) use ($ids, $action, $desks, $file, &$noted): array {
            $staff = officeStaffMerged($staff, $desks) ?? $staff;
            $hired = (array) ($staff['hired'] ?? []);
            officeStaffNeeds($ids, $action, $hired, $desks);
            foreach ($ids as $id) {
                if ($action === 'office.hire') {
                    officeLetGoForget($file, $id);
                    $id === 'restore' && !array_key_exists($id, $hired) && officeStaffRestoreHired();
                    $hired[$id] ??= time();
                } elseif (array_key_exists($id, $hired)) {
                    // the note first: the agent sweeps as soon as the list says so
                    $noted[] = $id;
                    $note = officeLetGoNote($file, $id);
                    if ($note === null) {
                        throw new OfficeProblem('office_storage', 503);
                    }
                    $id === 'restore' && officeStaffRestoreClick($note);
                    unset($hired[$id]);
                }
            }
            $staff['hired'] = $hired;
            return $staff;
        });
    } catch (Throwable $e) {
        foreach ($noted as $id) {
            officeLetGoForget($file, $id);          // the list wasn't written: still hired, so never let go
        }
        throw $e;
    }
    return ['ok' => true, 'hired' => array_keys(officeHired())];
}

/*
 * The note that a desk was let go HERE, by office.fire — the one way to let a desk go (the Team Lead's «Let go…», a desk's
 * ⋯ menu and its own let-go dialog all end in it): data/office/letgo-<desk>.json beside the staff list,
 * {v: 1, t: when, id: 12 hex, server}. The agent clears a desk away, Ms. Dustdevil's storerooms and Mr. Restori's
 * set-asides with it, only by such a note (agent/lib/letgo.php; until 1.99.12 «isn't hired» was enough: a fresh office
 * that hired its first desks deleted the storerooms of the office before it for good). It stays until the desk is hired
 * again (what a desk's look writes after a restart goes by it too); what is deleted for good is done once per note
 * (letGoSpend()). Pure functions, the agent loads this file for them.
 *
 * A note counts only as written here: a copy of it (a restored or moved data folder) is a new file, its ctime — which no
 * copy can set — isn't the note's own time; a dataset sent to another server keeps its ctimes, but not the server's GUID.
 * Any doubt: no note, nothing is cleared away.
 */
const OFFICE_LETGO_SLACK = 120;      // s between a note's own time and its file's ctime at most

function officeLetGoFile(string $staffFile, string $desk): string
{
    return dirname($staffFile) . "/letgo-$desk.json";
}

/** This server for a note: a hash of the GUID its licence is registered to, else its flash's ('' when Unraid names none) */
function officeLetGoServer(string $varIni = '/var/local/emhttp/var.ini'): string
{
    $var = is_file($varIni) ? (@parse_ini_file($varIni, false, INI_SCANNER_RAW) ?: []) : [];
    $guid = trim((string) ($var['regGUID'] ?? '')) ?: trim((string) ($var['flashGUID'] ?? ''));
    return $guid === '' ? '' : substr(hash('sha256', 'uso-letgo:' . strtoupper($guid)), 0, 16);
}

/** $desk let go now: noted. The note's id, or null when it couldn't be written. */
function officeLetGoNote(string $staffFile, string $desk): ?string
{
    $id = bin2hex(random_bytes(6));
    $note = (string) json_encode(['v' => 1, 't' => time(), 'id' => $id, 'server' => officeLetGoServer()]);
    return officeWriteAtomic(officeLetGoFile($staffFile, $desk), $note, 0600) ? $id : null;
}

/**
 * The note that $desk was let go here — null: none, or one that can't be trusted (see above)
 *
 * @return array{t: int, id: string}|null
 */
function officeLetGoNoted(string $staffFile, string $desk): ?array
{
    $file = officeLetGoFile($staffFile, $desk);
    clearstatcache(true, $file);
    $st = @lstat($file);
    if ($st === false || ($st['mode'] & 0170000) !== 0100000 || $st['size'] > 4096) {
        return null;
    }
    $j = json_decode((string) @file_get_contents($file), true);
    return is_array($j) && ($j['v'] ?? null) === 1 && is_int($j['t'] ?? null) && is_string($j['id'] ?? null) && preg_match('/^[0-9a-f]{12}$/D', $j['id'])
        && ($j['server'] ?? null) === officeLetGoServer() && abs($st['ctime'] - $j['t']) <= OFFICE_LETGO_SLACK
        ? ['t' => $j['t'], 'id' => $j['id']] : null;
}

/** $desk hired: an earlier let-go's note (and that it was carried out) goes */
function officeLetGoForget(string $staffFile, string $desk): void
{
    $file = officeLetGoFile($staffFile, $desk);
    @unlink($file);
    @unlink("$file.done");
}

/**
 * Mr. Restori hired (again): his let-go's click and its job's state (letgo-click.json, letgo-tries.json beside his
 * journals) go — the third review's F4: an earlier let-go's click must never stand for a later one (the agent's
 * officeAsidesHiredAgain() the same, for a list changed elsewhere). Only plain files there, never through a link.
 */
function officeStaffRestoreHired(): void
{
    $dir = OFFICE_DATA . '/restore';
    clearstatcache(true, $dir);
    if (is_link($dir) || !is_dir($dir)) {
        return;
    }
    foreach (['letgo-click.json', 'letgo-tries.json'] as $f) {
        clearstatcache(true, "$dir/$f");
        if (is_file("$dir/$f") && !is_link("$dir/$f")) {
            @unlink("$dir/$f");
        }
    }
}

/**
 * Mr. Restori let go by this click (1.99.8, the second reviews' N3): noted beside his journals too —
 * data/restore/letgo-click.json with the note's own id, so that the agent deletes only by journals that were there at this
 * let-go (agent/lib/leftovers.php, officeAsidesLetGoHere()). Only into his journals' folder while it is a real folder
 * (none: nothing of his to delete).
 */
function officeStaffRestoreClick(string $id): void
{
    $dir = OFFICE_DATA . '/restore';
    clearstatcache(true, $dir);
    if (!is_link($dir) && is_dir($dir)) {
        officeWriteAtomic("$dir/letgo-click.json", (string) json_encode(['v' => 1, 't' => time(), 'id' => $id]), 0600);
    }
}

/**
 * A desk that needs a colleague (desk.json "needs": Jack Emby, the intern, works only under Ms. Moverelli): hired only
 * while she is hired or comes in the same request; she is let go only once nobody hired needs her. Inside the staff
 * file's lock — two requests can't slip past each other. Refusals: needs_colleague {desk, with}, needed_by {desk, by}.
 */
function officeStaffNeeds(array $ids, string $action, array $hired, array $desks): void
{
    foreach ($ids as $id) {
        if ($action === 'office.hire') {
            $need = $desks[$id]['needs'] ?? null;
            if ($need !== null && !isset($hired[$need]) && !in_array($need, $ids, true)) {
                throw new OfficeProblem('needs_colleague', 409, ['desk' => $id, 'with' => $need]);
            }
            continue;
        }
        foreach (array_keys($hired) as $other) {
            if ($other !== $id && !in_array($other, $ids, true) && ($desks[$other]['needs'] ?? null) === $id) {
                throw new OfficeProblem('needed_by', 409, ['desk' => $id, 'by' => (string) $other]);
            }
        }
    }
}

const OFFICE_ORDER_MAX = 64;      // ids in an office.staff_order request — far more than there are desks

/** @return list<string>  every desk's id in the order the office shows them (see the head of this file) */
function officeStaffOrder(): array
{
    return officeStaffOrderOf(officeStaff(), officeDesks());
}

/**
 * Every desk's id in the order the office shows them: the always-there desks (the team lead) first, then the
 * user's order (staff.json "order", cleaned by officeStaffOrderClean()), then the rest in desk.json's order.
 *
 * @param array $desks officeDesks() (in desk.json's order)
 * @return list<string>
 */
function officeStaffOrderOf(array $staff, array $desks): array
{
    $first = array_keys(array_filter($desks, fn ($d) => !empty($d['always'])));
    $own = officeStaffOrderClean(is_array($staff['order'] ?? null) ? $staff['order'] : [], $desks);
    return array_values(array_unique(array_merge($first, $own, array_keys($desks))));
}

/**
 * The user's order as the office takes it: desks that went into another one as that one (at the earlier place),
 * only desks that exist, never one that is always there (the team lead stays first), each once.
 *
 * @param array $desks officeDesks()
 * @return list<string>
 */
function officeStaffOrderClean(array $order, array $desks): array
{
    $out = [];
    foreach ($order as $id) {
        if (!is_string($id)) {
            continue;
        }
        if (!isset($desks[$id]) && isset(OFFICE_DESKS_MERGED[$id])) {
            $id = OFFICE_DESKS_MERGED[$id];
        }
        if (isset($desks[$id]) && empty($desks[$id]['always']) && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

/**
 * office.staff_order {order: [desk, …]} — «Change the order» at the reception: the desks in the order the user
 * wants them (the hired ones; the page sends them all after every move). Ids of desks that don't exist are dropped,
 * the team lead stays first, an empty list goes back to desk.json's order («As at the start»). Kept in staff.json
 * under its lock; answers the order every desk now has.
 */
function officeStaffOrderAction(array $data): array
{
    if (!array_key_exists('order', $data)) {
        throw new OfficeProblem('missing_field', 400, ['field' => 'order']);
    }
    $order = $data['order'];
    if (!is_array($order) || !array_is_list($order) || count($order) > OFFICE_ORDER_MAX
        || count(array_filter($order, 'is_string')) !== count($order)) {
        throw new OfficeProblem('bad_request', 400);
    }
    $desks = officeDesks();
    $clean = officeStaffOrderClean($order, $desks);
    $staff = officeStaffChange(officeStaffFile(), function (array $staff) use ($clean, $desks): array {
        $staff = officeStaffMerged($staff, $desks) ?? $staff;
        if ($clean) {
            $staff['order'] = $clean;
        } else {
            unset($staff['order']);
        }
        return $staff;
    });
    return ['ok' => true, 'order' => officeStaffOrderOf($staff, $desks)];
}

/**
 * Reads, changes and writes staff.json under its lock (new file + rename, officeWriteAtomic()).
 * Throws office_storage when its folder (data/office, made by the agent) isn't there or writable.
 *
 * @param callable(array): array $change  the list as read => the list to write
 */
function officeStaffChange(string $file, callable $change): array
{
    $dir = dirname($file);
    clearstatcache(true, $dir);
    if (is_link($dir) || !is_dir($dir) || !is_writable($dir)) {
        throw new OfficeProblem('office_storage', 503);
    }
    $h = @fopen("$dir/.staff.lock", 'c');
    if (!$h || !flock($h, LOCK_EX)) {
        throw new OfficeProblem('office_storage', 503);
    }
    try {
        $staff = $change(officeReadJson($file) ?? []);
        $staff['hired'] = (object) (array) ($staff['hired'] ?? []);
        if (!officeWriteAtomic($file, (string) json_encode($staff, JSON_UNESCAPED_SLASHES), 0644)) {
            throw new OfficeProblem('office_storage', 503);
        }
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
    return $staff;
}

/**
 * The staff list with every desk that went into another one (OFFICE_DESKS_MERGED) replaced by that
 * one — hired since the earlier of the two; in the user's order at the earlier of the two places —, or
 * null when there is nothing to replace. Only while the old desk is gone and the one that took over exists.
 *
 * @param array $desks officeDesks()
 */
function officeStaffMerged(array $staff, array $desks): ?array
{
    $hired = (array) ($staff['hired'] ?? []);
    $order = is_array($staff['order'] ?? null) ? array_values($staff['order']) : null;
    $changed = $reordered = false;
    foreach (OFFICE_DESKS_MERGED as $old => $new) {
        if (isset($desks[$old]) || !isset($desks[$new])) {
            continue;
        }
        if (array_key_exists($old, $hired)) {
            $since = (int) $hired[$old];
            $hired[$new] = array_key_exists($new, $hired) ? min((int) $hired[$new], $since) : $since;
            unset($hired[$old]);
            $changed = true;
        }
        if ($order !== null && in_array($old, $order, true)) {
            // the one that took over once, at the earlier of the two places; nothing else in the list is touched
            $next = [];
            $placed = false;
            foreach ($order as $id) {
                if ($id === $old || $id === $new) {
                    if ($placed) {
                        continue;
                    }
                    [$id, $placed] = [$new, true];
                }
                $next[] = $id;
            }
            $order = $next;
            $reordered = true;
        }
    }
    if (!$changed && !$reordered) {
        return null;
    }
    $staff['hired'] = $hired;
    if ($reordered) {
        $staff['order'] = $order;
    }
    return $staff;
}
