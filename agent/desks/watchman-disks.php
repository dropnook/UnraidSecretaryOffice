<?php
declare(strict_types=1);

/*
 * The Night Watchman's disks (2.0.4): what fails and Unraid doesn't say, or not what it means. What a disk's or a pool's
 * state is lies in agent/lib/diskstate.php (with the stop boards and where they come from), the look at them and its memory in
 * agent/lib/disklook.php (Dr. Hippocrash looks with the same); here: what he tells.
 *
 *   hw_unmount  a disk or pool of Unraid's that can't be mounted (fsStatus «Unmountable…») — told, with a board: Unraid offers
 *               ⟦Format⟧ right beside it, one button for all of them. One nobody ever saw mounted, at a place where nothing ran before:
 *               most often new and empty — a quiet line after ten minutes, told after a day.
 *   hw_member   a device of a pool that doesn't work, whatever the pool's own state says: ZFS (data, special, dedup, log;
 *               cache and spare a quiet line), btrfs (missing; back, but behind; its error counters grew) — told once, with what
 *               reserve is left. Nothing while the user replaces or removes it. And a device that left its pool, which bears less
 *               since (diskLookPool()): Unraid takes a missing one out by itself, and the pool looks healthy after that. And one that may run on
 *               an old state (`split`): said without ever naming a disk the old one.
 *
 * Only with the array started (never while it starts, stops, formats or runs in maintenance mode: diskstateReady()), the
 * day's rounds only. Nothing wakes and no disk is read: disks.ini and /sys/fs/btrfs are RAM; `zpool status` and `btrfs device
 * stats` are asked about awake pools only, once a round and with a time limit.
 *
 * What he remembers, in state.json `disks`: what a look needs of the ones before it (agent/lib/disklook.php), and
 *   known    key => {sit, id, where, t, rank, ok}: what is broken and booked. Ends when he sees it healed, gone or another disk in its
 *            place: the next time it breaks is told anew. While it stays broken it is told once — again only when it got worse than ever.
 */

require_once __DIR__ . '/../lib/disklook.php';

/**
 * The look against what he knows ($st['disks']): new entries, those that ended closed by himself. Taken over anew he starts
 * without `known`: a broken disk is never «normal».
 *
 * @return list<string>  the kinds booked new
 */
function watchmanDisksCompare(array &$book, array &$st, ?array $look, int $now, bool $fresh = false): array
{
    if ($look === null) {
        return [];
    }
    $mem = array_diff_key(diskLookMem($st['disks'] ?? null), ['new' => 1]);
    if ($fresh) {
        $mem['known'] = [];
    }
    $mem = diskRemember($mem, $look, $now);
    $added = [];
    $is = array_fill_keys($look['keep'], true);
    foreach ($look['unmount'] as $key => $x) {
        $is[$key] = true;
        $first = $mem['first']["$key|{$x['id']}"];
        if ($x['sit'] === 'unsure' && $now - $first < DISKSTATE_WAIT && ($mem['known'][$key]['id'] ?? null) !== $x['id']) {
            continue;                           // assigned a moment ago, perhaps: the user is at it
        }
        $added[] = watchmanDisksNote($book, $mem, 'hw_unmount', $key, ['name' => $x['n']] + array_filter(array_diff_key($x, ['n' => 1]), fn ($v) => $v !== false && $v !== []), $x['n'], $now, $now - $first);
    }
    foreach ($look['members'] as $key => $x) {
        $is[$key] = true;
        if ($x['busy'] && !isset($mem['known'][$key])) {
            continue;                           // being replaced: the user is at it
        }
        $p = ['name' => $x['n']] + array_filter(array_diff_key($x, ['n' => 1, 'busy' => 1]), fn ($v) => $v !== false && $v !== []);
        if (in_array($x['sit'], ['errors', 'checksums'], true)) {
            // the kernel's log says the same (hw_io): once is enough; an event — answered, the next growth a day later is a new one, over
            // (a clean scrub), the next one is new at once
            $last = array_values(array_filter($book, fn ($e) => ($e['key'] ?? '') === "hw_member:$key"));
            $added[] = watchmanHwNote($book, 'hw_member', "hw_member:$key", $p, !watchmanDisksLogged($book, $p), $now, ($last ? end($last)['by'] : null) === 'healed' ? 0 : 86400);
            continue;
        }
        $added[] = watchmanDisksNote($book, $mem, 'hw_member', $key, $p, $x['pool'], $now);
    }
    // a pool that may run on an old state: what else is open about it keeps its line, but sends nobody to do anything (diskstateBoard())
    $split = array_column(array_filter($look['members'], fn (array $x) => $x['sit'] === 'split'), 'pool');
    foreach ($book as $i => $e) {
        if (($e['kind'] ?? '') === 'hw_member' && watchmanOpen($e) && !in_array($e['p']['sit'] ?? '', ['split', 'gone', 'bare'], true) && in_array($e['p']['pool'] ?? null, $look['pools'], true)) {
            $book[$i]['p'] = (in_array($e['p']['pool'], $split, true) ? ['split' => true] : []) + array_diff_key($e['p'], ['split' => 1]);
        }
    }
    // what is over: he looked, and it is healed, replaced or no longer assigned. Not looked at (asleep, starting, its disk gone): stays
    foreach ($mem['known'] as $key => $k) {
        $where = (string) ($k['where'] ?? '');
        $looked = str_starts_with((string) $key, 'disk:') ? in_array($where, $look['judged'], true) : in_array($where, $look['pools'], true);
        if (isset($is[$key]) || (!$looked && in_array($where, $look['names'], true))) {
            continue;
        }
        watchmanDisksOver($book, (string) $key, $now);
        unset($mem['known'][$key]);
    }
    // a scrub found nothing on a btrfs: what its devices lacked is there, their old errors are done with
    foreach ($look['btrfs']['scrub'] as $uuid => $x) {
        foreach (array_keys($x['lag']) as $devid) {
            watchmanDisksOver($book, "btrfs:$uuid:$devid:errors", $now, $x['at']);
            watchmanDisksOver($book, "btrfs:$uuid:$devid:checksums", $now, $x['at']);
        }
    }
    $mem['known'] = array_slice($mem['known'], -DISKLOOK_MAX, null, true);
    $st['disks'] = ['v' => 1] + $mem;
    return array_values(array_filter($added));
}

/**
 * Something broken: booked once, brought up to date while its entry is open. Another disk in its place, or worse than it ever was:
 * told again (an answered entry stays as it is, a new one comes). $age: since when, for what ripens (diskstateRank()) — an answer
 * holds for that too.
 */
function watchmanDisksNote(array &$book, array &$mem, string $kind, string $key, array $p, string $where, int $now, int $age = PHP_INT_MAX): ?string
{
    $rank = diskstateRank($p['sit'], $age);
    $id = (string) ($p['id'] ?? '');
    $k = $mem['known'][$key] ?? null;
    $other = $k !== null && $id !== '' && ($k['id'] ?? '') !== '' && $k['id'] !== $id;       // another disk by now, and broken as well (or rebuilt from the same content)
    $open = null;
    $noted = false;
    foreach ($book as $i => $e) {
        if (($e['key'] ?? '') !== "$kind:$key") {
            continue;
        }
        if (watchmanOpen($e)) {
            $open = $i;
        } elseif ($k !== null && (int) $e['time'] >= (int) $k['t']) {
            $noted = true;
        }
    }
    // answered: its entry may leave the book after its 90 days, the disk is as broken as before. What only got older is no news then
    $answered = $k !== null && !$other && ($noted || !empty($k['ok']));
    $was = $k === null || $other ? -1 : (int) ($k['rank'] ?? 0);
    $worse = $rank > $was && !($answered && $k['sit'] === $p['sit']);
    $ok = $answered && !$worse;
    $mem['known'][$key] = ['sit' => $p['sit'], 'id' => $id !== '' ? $id : (string) ($k['id'] ?? ''), 'where' => $where, 't' => $worse || $k === null ? $now : (int) $k['t'],
                           'rank' => max($rank, $was)] + ($ok ? ['ok' => true] : []);
    if ($open !== null) {
        if (($book[$open]['p'] ?? []) !== $p) {
            $book[$open]['p'] = $p;
            $book[$open]['last'] = $now;
        }
        if ($worse && $k !== null) {
            $book[$open]['told'] = null;
        }
        if ($rank > 0) {
            $book[$open]['important'] = true;
        }
        $mem['known'][$key]['t'] = min((int) $mem['known'][$key]['t'], (int) $book[$open]['time']);
        return null;
    }
    if ($ok) {
        return null;                            // answered, and still as it was. Not answered and gone from the book (an older office dropped it): booked again
    }
    $e = watchmanEntry($kind, "$kind:$key", $now, $p);
    if ($rank > 0) {
        $e['important'] = true;
    }
    $book[] = $e;
    return $kind;
}

/** Its open entry, closed by himself: it is over ($before: only one that stood when that scrub began) */
function watchmanDisksOver(array &$book, string $key, int $now, int $before = PHP_INT_MAX): void
{
    foreach ($book as $i => $e) {
        if (in_array($e['key'] ?? '', ["hw_unmount:$key", "hw_member:$key"], true) && watchmanOpen($e) && (int) $e['time'] <= $before) {
            $book[$i]['noted'] = $now;
            $book[$i]['by'] = 'healed';
        }
    }
}

/** Does an open entry from the kernel's log (hw_io) tell of this very disk already? */
function watchmanDisksLogged(array $book, array $p): bool
{
    foreach ($book as $e) {
        if (($e['kind'] ?? '') === 'hw_io' && watchmanOpen($e) && ($p['name'] ?? '') !== '' && ($e['p']['disk'] ?? null) === $p['name']) {
            return true;
        }
    }
    return false;
}

// ===================================================================== words

/** What an entry calls the device: its name — or, when nobody can name it, that it is unknown and what it was called once ('' without $lang: the page writes it) */
function watchmanDisksName(array $p, ?string $lang): string
{
    if ((string) ($p['name'] ?? '') !== '') {
        // Unraid calls a pool's first disk like the pool itself: with its serial then
        return $p['name'] . (($p['pool'] ?? null) === $p['name'] && empty($p['array']) && ($p['id'] ?? '') !== '' ? " ({$p['id']})" : '');
    }
    if ($lang === null) {
        return '';
    }
    return isset($p['nr']) ? officeNotifyText('', 'disk.unknown_nr', ['nr' => (int) $p['nr']], $lang)
        : (($p['former'] ?? '') !== '' ? officeNotifyText('', 'disk.unknown', ['dev' => (string) $p['former']], $lang) : officeNotifyText('', 'disk.unknown_any', [], $lang));
}

/** An entry's words; `reserve` and what is a sentence of its own in words of $lang (null: the page writes it itself) */
function watchmanDisksText(array $e, ?string $lang): array
{
    $p = (array) ($e['p'] ?? []);
    $out = ['name' => watchmanDisksName($p, $lang), 'fs' => diskstateFs((string) ($p['fs'] ?? ''), $lang), 'was' => diskstateFs((string) ($p['was'] ?? ''), $lang),
            'reason' => (string) ($p['reason'] ?? ''), 'old' => (string) ($p['old'] ?? ''), 'pool' => (string) ($p['pool'] ?? $p['name'] ?? '')];
    if (($e['kind'] ?? '') === 'hw_member') {
        [$k, $n] = watchmanDisksReserve($p);
        $out += ['state' => (string) ($p['state'] ?? ''), 'grew' => (int) ($p['grew'] ?? 0), 'errors' => (int) ($p['errors'] ?? 0),
                 'reserve' => $lang === null ? '' : officeNotifyText('watchman', $k, ['n' => $n], $lang)];
    }
    return $out;
}

/** The pool's reserve: which words, and how many devices more */
function watchmanDisksReserve(array $p): array
{
    $left = $p['left'] ?? null;
    return [$left === null ? 'reserve.unknown' : ($left === 0 ? 'reserve.none' : 'reserve.some'), (int) $left];
}

/** Its words' shape: the situation (entry.hw_unmount_lost, entry.hw_member_last …); switched off, or an array disk: their own */
function watchmanDisksVariant(array $e): ?string
{
    $p = (array) ($e['p'] ?? []);
    $sit = $p['sit'] ?? null;
    if (!in_array($e['kind'] ?? '', ['hw_unmount', 'hw_member'], true) || !isset(DISKSTATE_RANK[$sit])) {
        return null;
    }
    if ($e['kind'] === 'hw_member' && in_array($sit, ['last', 'reserve', 'bare', 'gone'], true)) {
        $sit = !empty($p['array']) ? 'array' : (!empty($p['off']) && $sit !== 'gone' ? 'offline' : $sit);
    }
    return "{$e['kind']}_$sit";
}

/** The stop board of an open entry for the page: calm or not, its sentences' keys (public/lang disk.stop.*), parts: what each sentence of its own says (DISKSTATE_PARTS) — null: none */
function watchmanDisksBoard(array $e): ?array
{
    $b = watchmanDisksVariant($e) === null || !watchmanOpen($e) ? null : diskstateBoard((array) $e['p']);
    return $b === null ? null : $b + ['parts' => array_intersect_key(DISKSTATE_PARTS, array_flip($b['say']))];
}

/** The board under an entry, in words for a notification ('' none) */
function watchmanDisksStop(array $e, string $lang): string
{
    return watchmanDisksVariant($e) === null ? '' : diskstateBoardText((array) $e['p'], watchmanDisksText($e, $lang), $lang);
}

/**
 * Dr. Hippocrash (while hired) has the table of a disk that can't be mounted in his file: his card first, before any other step — with the table gone, stopping the array for a check
 * may be the wrong one. '' : he hasn't, or it is another kind of trouble. $data, $hired: the tests'
 */
function watchmanDisksFiled(array $e, string $lang, ?string $data = null, ?bool $hired = null): string
{
    $p = (array) ($e['p'] ?? []);
    if (($e['kind'] ?? '') !== 'hw_unmount' || !in_array($p['sit'] ?? '', ['lost', 'lost_place'], true) || !($hired ?? deskHired('hippocrash'))) {
        return '';
    }
    $file = (readJson($data ?? DATA_DIR . '/hippocrash-file.json') ?? [])['disks'][(string) ($p['id'] ?? '')] ?? null;
    return is_array($file['table'] ?? null) ? officeNotifyText('watchman', 'doctor_first', ['name' => watchmanDisksName($p, $lang)], $lang) : '';
}

/** At risk now: an alert — data one wrong click or one more failure from being gone (a pool that shrank: when its disk isn't connected any more) */
function watchmanDisksAlert(array $entries): bool
{
    return (bool) array_filter($entries, fn ($e) => watchmanDisksVariant($e) !== null
        && (DISKSTATE_RANK[$e['p']['sit']] >= 2 || ($e['p']['sit'] === 'shrunk' && !empty($e['p']['gone']) && ($e['p']['left'] ?? null) === 0)));
}
