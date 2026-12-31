<?php
declare(strict_types=1);

/*
 * The Night Watchman's placeholder for containers whose names change (2.1.1, issue 30): a backup tool makes one per
 * run, `<name>-<id>-<time>`, and an exception for exactly one name is of no use for the next. The user himself types a
 * name with a `*` — nothing is recognised by itself. Functions only; the rule lies with the others in rules.json
 * (watchman-rules.php), made at an open entry or in his setup:
 *
 *   {"cat": "container", "kinds": [WATCH_LIKE_KINDS], "on": {"like": "nightly-view-*"}, "rights": ["-v /var/run/docker.sock"], …}
 *
 * `*` stands for any characters, also none; everything else is literal (string functions, never a regular expression).
 * At least WATCH_LIKE_MIN fixed characters before the first `*`: four or fewer («db-», «app-», «web-», «plex») are the
 * beginning of many containers that have nothing to do with each other.
 *
 * `rights` are the rights that were there when the user said yes — the page shows them, and what it sends back is held
 * against what is really there. The rule lets through a container whose name fits AND whose rights (watchmanContainerTokens():
 * privileged, the server's network and processes, capabilities, devices, the Docker socket, the whole server, open ports)
 * are all among them. One more, and he tells it: who names a container like the series gets nothing but what the series has.
 * The image is not compared. Made in the setup while no open entry fits, `rights` is empty: only containers without
 * special rights pass (they do anyway) — the first one with rights is told and answered at its entry.
 *
 * Nothing grows with the names: the rule brings ONE line of the book up to date (watchmanLikeNote(): how often, the last
 * WATCH_LIKE_NAMES names); a container it let in is known as let in by it (baseline containers.<name>.like: rule => the
 * rights it let in) and forgotten as soon as it is gone, instead of after WATCH_FORGET; the data flow forgets it after a day.
 * Lifted, what it let in is no longer known: still there, the next round tells it (watchmanLikeSettle()).
 *
 * An older office (2.1.0) doesn't know the shape: it leaves the rule in the file and tells the containers again — louder, never
 * quieter —, takes what was let in for known, and rewrites those lines without `like`.
 */
const WATCH_LIKE_MIN    = 5;               // fixed characters before the first *
const WATCH_LIKE_CHARS  = '/^[A-Za-z0-9][A-Za-z0-9 _.+()*-]{0,99}$/D';       // WATCH_HAND_NAME's, and the *
const WATCH_LIKE_KINDS  = ['container_new', 'container_privileged', 'container_host', 'container_ports', 'container_rights', 'container_plain'];
const WATCH_LIKE_RIGHTS = 60;              // rights a rule holds at most …
const WATCH_LIKE_BYTES  = 3000;            // … and their bytes (rules.json, the night shift's copy)
const WATCH_LIKE_NAMES  = 10;              // names its line in the book keeps, the last ones
const WATCH_LIKE_GUESS  = 8;               // a suggestion is this long at least before its *, else it is the whole name and a *
const WATCH_LIKE_FLOW   = 86400;           // a series' container gone this long: its data flow is forgotten
const WATCH_LIKE_TOKEN  = '#^(?:--privileged|--(?:network|pid|ipc)=host|--cap-add=[A-Z0-9_]{1,40}|--device=[^\x00-\x1f]{1,200}|-p [^\x00-\x1f]{1,120}|-v /(?:(?:var/)?run/docker\.sock)?)$#D';

/** Does a name fit? `*` any characters (also none), all else literal, upper and lower case as written */
function watchmanLikeMatch(string $like, string $name): bool
{
    $parts = explode('*', $like);
    $first = array_shift($parts);
    $last = array_pop($parts);
    if ($last === null) {
        return $name === $like;
    }
    $at = strlen($first);
    $end = strlen($name) - strlen($last);
    if ($end < $at || !str_starts_with($name, $first) || !str_ends_with($name, $last)) {
        return false;
    }
    foreach ($parts as $x) {
        $p = $x === '' ? $at : strpos($name, $x, $at);
        if ($p === false || $p + strlen($x) > $end) {
            return false;
        }
        $at = $p + strlen($x);
    }
    return true;
}

/** What was typed, as a rule keeps it (`**` is `*`); refused with what is wrong: no `*`, too little before it, a character no name has */
function watchmanLikeClean(string $value): string
{
    $like = preg_replace('/\*{2,}/', '*', trim($value)) ?? '';
    $at = strpos($like, '*');
    if ($at === false) {
        throw new Problem('watch_like_star');
    }
    if ($at < WATCH_LIKE_MIN) {
        throw new Problem('watch_like_short', ['min' => WATCH_LIKE_MIN]);
    }
    if (!preg_match(WATCH_LIKE_CHARS, $like)) {
        throw new Problem('watch_like_bad');
    }
    return $like;
}

/** A rule's placeholder in exactly its shape */
function watchmanLikeOk(mixed $like): bool
{
    try {
        return is_string($like) && watchmanLikeClean($like) === $like;
    } catch (Problem) {
        return false;
    }
}

/**
 * Rights as a rule holds them: a list of watchmanContainerTokens()' flags, each once, sorted — null when it is anything
 * else, or more than a rule holds
 *
 * @return list<string>|null
 */
function watchmanLikeRights(mixed $rights): ?array
{
    if (!is_array($rights) || !array_is_list($rights) || count($rights) > WATCH_LIKE_RIGHTS) {
        return null;
    }
    foreach ($rights as $t) {
        if (!is_string($t) || !preg_match(WATCH_LIKE_TOKEN, $t)) {
            return null;
        }
    }
    $rights = array_values(array_unique($rights));
    sort($rights);
    return strlen(jsonEncode($rights)) <= WATCH_LIKE_BYTES ? $rights : null;
}

/** An open entry's container with all its rights: what is new, and for one he knows what it had before ($known: the baseline's) */
function watchmanLikeOf(array $e, array $known): ?array
{
    $name = $e['p']['name'] ?? null;
    if (!is_string($name) || $name === '' || isset($e['p']['names']) || !in_array($e['kind'] ?? '', WATCH_LIKE_KINDS, true)) {
        return null;
    }
    $had = ($e['kind'] ?? '') === 'container_new' ? [] : (array) ($known[$name]['tokens'] ?? []);
    return watchmanLikeRights(array_values(array_unique(array_merge($had, (array) ($e['p']['tokens'] ?? [])))));
}

/**
 * A suggestion for a name, only ever a help: up to the first part that looks made by a machine (a time, a number of four digits,
 * a hash, letters and digits mixed — not a word with a number behind it) — `nightly-view-3f9c21-20261230T021500` →
 * `nightly-view-*`. Never too wide: with less than WATCH_LIKE_GUESS characters before the `*`, or when it would also fit a
 * container he knows that isn't of the series ($known: names), it is the whole name and a `*`. '' when even that is none.
 *
 * @param list<string> $known
 */
function watchmanLikeGuess(string $name, array $known = []): string
{
    $cut = watchmanLikeCut($name);
    $whole = substr($name, 0, 99) . '*';
    $like = $cut !== null && strlen($cut) >= WATCH_LIKE_GUESS ? "$cut*" : $whole;
    if ($like !== $whole) {
        foreach ($known as $k) {
            if ($k !== $name && watchmanLikeMatch($like, $k) && watchmanLikeCut($k) !== $cut) {
                $like = $whole;
                break;
            }
        }
    }
    return watchmanLikeOk($like) ? $like : '';
}

/** A name up to its first part that looks made by a machine, its separator with it; null when none does */
function watchmanLikeCut(string $name): ?string
{
    $parts = preg_split('/([-_.])/', $name, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $cut = (string) ($parts[0] ?? '');
    for ($i = 1; $i + 1 < count($parts); $i += 2) {
        $cut .= $parts[$i];
        $x = $parts[$i + 1];
        if (preg_match('/^(?:\d{4,}|\d{6,8}T?\d{4,6}Z?|[0-9a-f]{8,}|(?![A-Za-z]+\d{1,3}$)(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{6,})$/D', $x)) {
            return $cut;
        }
        $cut .= $x;
    }
    return null;
}

/** The rules with a placeholder among those that apply (watchmanRules()) @return list<array> */
function watchmanLikes(array $rules): array
{
    return array_values(array_filter($rules, fn ($r) => isset($r['on']['like'])));
}

/** May this container pass by one of them, with exactly these rights? */
function watchmanLikeMay(array $likes, string $name, array $tokens): bool
{
    foreach ($likes as $r) {
        if (watchmanLikeMatch($r['on']['like'], $name) && !array_diff($tokens, $r['rights'])) {
            return true;
        }
    }
    return false;
}

/**
 * What an entry says of a container that fits a placeholder but has more rights: {like, more} — of the one that comes
 * nearest; [] when none fits, or one lets it through
 */
function watchmanLikeMore(array $likes, string $name, array $tokens): array
{
    $best = null;
    foreach ($likes as $r) {
        if (!watchmanLikeMatch($r['on']['like'], $name)) {
            continue;
        }
        $more = array_values(array_diff($tokens, $r['rights']));
        if (!$more) {
            return [];
        }
        if ($best === null || count($more) < count($best['more'])) {
            $best = ['like' => $r['on']['like'], 'more' => $more];
        }
    }
    return $best ?? [];
}

/**
 * Before the containers are compared: what a placeholder let in stays known only while that rule is there and still
 * allows it — lifted, or its rights taken back, it is news again (watchmanContainersCompare() tells it, if it is still there)
 */
function watchmanLikeSettle(array &$known, array $likes): void
{
    $rules = array_column($likes, null, 'id');
    foreach ($known as $name => $k) {
        if (!is_array($k) || !is_array($k['like'] ?? null)) {
            continue;
        }
        foreach ($k['like'] as $rid => $let) {
            $r = $rules[$rid] ?? null;
            if ($r !== null && watchmanLikeMatch($r['on']['like'], (string) $name) && !array_diff((array) $let, $r['rights'])) {
                continue;
            }
            if (($k['new'] ?? null) === $rid) {
                unset($known[$name]);          // known only because it let it in
                continue 2;
            }
            $k['tokens'] = array_values(array_diff((array) ($k['tokens'] ?? []), (array) $let));
            unset($k['like'][$rid]);
        }
        $known[$name] = $k['like'] ? $k : array_diff_key($k, ['like' => 1]);
    }
}

/** A container the rule lets through becomes known as let in by it — as it is now, never with more than the rule allows */
function watchmanLikeAdopt(array &$b, array $e, array $seen, array $rule, int $now): void
{
    $name = (string) ($e['p']['name'] ?? '');
    if (!isset($seen['containers'][$name])) {
        return;                       // gone meanwhile: if it comes back, he looks at it again
    }
    $let = array_values(array_intersect((array) ($e['p']['tokens'] ?? []), (array) ($seen['containers'][$name]['tokens'] ?? []), $rule['rights']));
    $k = $e['kind'] === 'container_new' ? ['tokens' => [], 'new' => $rule['id']] : (array) ($b['containers'][$name] ?? ['tokens' => []]);
    $tokens = array_values(array_unique(array_merge((array) ($k['tokens'] ?? []), $let)));
    sort($tokens);
    $like = (array) ($k['like'] ?? []);
    $like[$rule['id']] = array_values(array_unique(array_merge((array) ($like[$rule['id']] ?? []), $let)));
    $b['containers'][$name] = ['tokens' => $tokens, 'seen' => $now, 'like' => $like] + $k;
}

/**
 * One line of the book for all a placeholder lets through (kind $kind, its key the placeholder itself: no container's name
 * has a `*`), brought up to date: how often, the last names, the rights met. True when the line is a new one.
 */
function watchmanLikeNote(array &$book, string $kind, string $like, array $e, int $now, array $by): bool
{
    $name = (string) ($e['name'] ?? '');
    $p = ['name' => $like, 'image' => (string) ($e['image'] ?? ''), 'tokens' => array_values((array) ($e['tokens'] ?? [])), 'names' => [$name]];
    foreach ($book as $i => $x) {
        if (($x['key'] ?? null) !== "$kind:$like" || watchmanOpen($x) || ($x['by'] ?? null) !== $by['by']) {
            continue;
        }
        $was = (array) ($x['p'] ?? []);
        $p['tokens'] = array_values(array_unique(array_merge((array) ($was['tokens'] ?? []), $p['tokens'])));
        sort($p['tokens']);
        $p['names'] = array_slice(array_values(array_unique(array_merge(array_diff((array) ($was['names'] ?? []), [$name]), [$name]))), -WATCH_LIKE_NAMES);
        $book[$i] = $by + ['p' => $p, 'count' => (int) ($x['count'] ?? 1) + 1, 'last' => $now, 'noted' => $now] + $x;
        return false;
    }
    $book[] = $by + ['noted' => $now] + watchmanEntry($kind, "$kind:$like", $now, $p);
    return true;
}

/** The data flow of a series' containers that are gone: forgotten after a day (else thirty times a day's names push the lasting ones out) */
function watchmanLikeFlow(array &$flow, array $likes, ?array $containers, int $now): void
{
    if (!$likes || $containers === null || !is_array($flow['containers'] ?? null)) {
        return;
    }
    foreach ($flow['containers'] as $name => $s) {
        if (!isset($containers[$name]) && $now - max((int) ($s['last'] ?? 0), (int) ($s['seen'] ?? 0)) > WATCH_LIKE_FLOW
            && array_filter($likes, fn ($r) => watchmanLikeMatch($r['on']['like'], (string) $name))) {
            unset($flow['containers'][$name]);
        }
    }
}

/** The rights the page showed when the user said yes (request field `rights`): null when it sent none @return list<string>|null */
function watchmanLikeSent(mixed $rights): ?array
{
    if ($rights === null) {
        return null;
    }
    return watchmanLikeRights($rights) ?? throw new Problem('bad_request');
}

/**
 * «Containers whose names begin like this …»: at an open entry ($id, the placeholder must fit it) or in his setup ($id null).
 * The rights: at the entry all that container has; in the setup those of the open entries that fit, none when none does. The page
 * showed them, and only what it showed is allowed: $rights must be exactly them (at the entry), or among them (in the setup) —
 * else watch_like_changed, and it shows them anew. The same placeholder again: the rule there is widened, its state before
 * kept in `was` for «Undo». Every open entry it lets through is noted at once; one with more rights stays open.
 */
function watchmanRuleLike(?string $id, string $value, ?array $rights, bool $sure, ?string $dir = null, ?int $now = null, bool $page = true): array
{
    $like = watchmanLikeClean($value);
    $dir ??= watchmanDir();
    $now ??= time();
    $seen = readJson("$dir/seen.json") ?? [];
    $res = watchmanRulesChange($dir, function (array $raw, array $d) use ($id, $like, $rights, $sure, $now, $seen): array {
        $known = (array) ($d['baseline']['containers'] ?? []);
        $have = watchmanRules($raw);
        $old = array_values(array_filter(watchmanLikes($have['rules']), fn ($r) => $r['on']['like'] === $like))[0] ?? null;
        $there = [];
        $mine = null;
        foreach ($d['book'] as $e) {
            $all = watchmanOpen($e) ? watchmanLikeOf($e, $known) : null;
            if ($all === null) {
                continue;
            }
            if (watchmanLikeMatch($like, $e['p']['name'])) {
                $there = array_merge($there, $all);
            }
            if ($e['id'] === $id) {
                $mine = [$e, $all];
            }
        }
        if ($id !== null) {
            if ($mine === null) {
                throw new Problem('watch_gone');
            }
            if (!watchmanLikeMatch($like, $mine[0]['p']['name'])) {
                throw new Problem('watch_like_other', ['name' => $mine[0]['p']['name']]);
            }
            if (!$sure && watchmanRuleAskThis($mine[0], [])) {
                throw new Problem('watch_rule_ask');
            }
            $there = $mine[1];
        }
        $rights ??= [];
        $may = array_values(array_unique(array_merge($there, $old['rights'] ?? [])));
        $new = watchmanLikeRights(array_values(array_unique(array_merge($rights, $old['rights'] ?? []))));
        if (array_diff($rights, $may) || ($id !== null && array_diff($may, $rights))) {
            throw new Problem('watch_like_changed');
        }
        if ($new === null) {
            throw new Problem('watch_like_many');
        }
        $list = is_array($raw['rules'] ?? null) && array_is_list($raw['rules']) ? $raw['rules'] : [];
        if ($old !== null) {
            $rule = ['rights' => $new, 'at' => $now] + $old;
            foreach ($list as $i => $r) {
                if (is_array($r) && ($r['id'] ?? null) === $old['id']) {
                    $list[$i] = ['rights' => $new, 'at' => $now, 'was' => ['rights' => $old['rights'], 'at' => $old['at']]] + $r;
                }
            }
        } else {
            if (count($have['rules']) >= WATCH_RULES_MAX || count(array_filter($have['rules'], fn ($r) => $r['cat'] === 'container')) >= WATCH_RULES_CAT) {
                throw new Problem('watch_rules_full');
            }
            $rule = ['id' => watchmanRuleNewId($raw), 'cat' => 'container', 'kinds' => WATCH_LIKE_KINDS, 'on' => ['like' => $like], 'at' => $now,
                     'from' => $id ?? 'hand', 'note' => '', 'rights' => $new];
            $list[] = $rule;
        }
        $raw['rules'] = $list;
        $noted = 0;
        foreach ($d['book'] as $i => $e) {
            if (watchmanOpen($e) && watchmanRuleCovers($rule, $e)) {
                watchmanLikeAdopt($d['baseline'], $e, $seen, $rule, $now);
                $d['book'][$i] = ['noted' => $now, 'by' => 'rule', 'rule' => $rule['id']] + $e;
                $noted++;
            }
        }
        return [$raw, $d, ['rule' => $rule, 'noted' => $noted]];
    });
    watchmanRuleSay('add', $res['rule']);
    $out = ['ok' => true, 'rule' => $res['rule']['id'], 'noted' => $res['noted']];
    if (!$page) {
        return $out;
    }
    watchmanMirrorKeep($dir);
    return $out + ['state' => watchmanPageState()];
}
