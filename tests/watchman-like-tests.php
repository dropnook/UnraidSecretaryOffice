<?php
declare(strict_types=1);

/*
 * The Night Watchman's placeholder for containers whose names change (agent/desks/watchman-like.php, 2.1.1, issue 30):
 * what a `*` fits and what it never does, both ways to make the rule, the rights it holds a container to, and that
 * nothing of his grows with the names. All names invented.
 */

/** A server of these tests in $tmp and his data folder: [paths, data, docker] — $cs is what Docker shows, by reference */
function watchLikeServer(string $tmp, array &$cs): array
{
    foreach (['plugins', 'extra', 'ssh/root'] as $d) {
        @mkdir("$tmp/src/$d", 0700, true);
    }
    foreach (['syslog' => '', 'go' => "#!/bin/bash\n", 'passwd' => "root:x:0:0::/root:/bin/bash\n", 'shadow' => 'root:$6$aa$bb:20000:0:99999:7:::' . "\n",
              'sec.ini' => "[Media]\nexport=\"e\"\nsecurity=\"private\"\n", 'sec_nfs.ini' => '', 'share.cfg' => "shareSMBEnabled=\"yes\"\n"] as $f => $text) {
        file_put_contents("$tmp/src/$f", $text);
    }
    $s = "$tmp/src";
    return [['syslog' => "$s/syslog", 'plugins' => "$s/plugins", 'go' => "$s/go", 'extra' => "$s/extra", 'passwd' => "$s/passwd", 'shadow' => "$s/shadow", 'ssh' => "$s/ssh",
             'sec' => "$s/sec.ini", 'sec_nfs' => "$s/sec_nfs.ini", 'share_cfg' => "$s/share.cfg", 'etc_passwd' => "$s/passwd"],
            "$tmp/data", function () use (&$cs) { return $cs; }];
}

const WATCH_LIKE_SOCK = '-v /var/run/docker.sock';

/** What a call is refused with (its key), null when it isn't */
function watchLikeNo(callable $f): ?string
{
    try {
        $f();
        return null;
    } catch (Problem $p) {
        return $p->key;
    }
}

function testWatchmanLikeName(): void
{
    $m = fn (string $like, string ...$names) => array_map(fn ($n) => watchmanLikeMatch($like, $n), $names);
    same('placeholder: any characters after it, also none — never a name that begins otherwise, never in another case',
        [true, true, true, false, false, false],
        $m('backup-view-*', 'backup-view-3f9c-20261230T021500', 'backup-view-x', 'backup-view-', 'backup-view', 'my-backup-view-1', 'Backup-view-1'));
    same('placeholder: in the middle and more than one — the pieces in their order, never overlapping', [true, false, true, false, false, true, false],
        array_merge($m('photo-*-view', 'photo-1-view', 'photo-view'), $m('photo-*-a-*-b', 'photo-1-a-2-b', 'photo-1-b-2-a', 'photo-1-a-b'), $m('abcde*de', 'abcdede', 'abcde')));
    same('placeholder: everything but the * is literal — a dot, a plus, brackets are no regular expression', [false, true, false, true, false, true],
        array_merge($m('media.v1*', 'mediaxv1-2', 'media.v1-2'), $m('media+*', 'mediaaa', 'media+a'), $m('media(1)*', 'media1', 'media(1)x')));
    same('placeholder: the same as a file pattern for every mix of these pieces (only *, the names have no other sign)', [], (function (): array {
        $bad = [];
        $bits = ['ab', 'b', 'a-b', '-', 'bab'];
        foreach ($bits as $x) {
            foreach ($bits as $y) {
                foreach ([["$x*$y"], ["$x*$y*"], ["$x*$y*$x"], ["*$x"]] as [$like]) {
                    foreach (['ab', 'abab', 'a-bab', '-', 'b-a-b', 'babab', 'ab-ab-ab', ''] as $n) {
                        if (watchmanLikeMatch($like, $n) !== fnmatch($like, $n)) {
                            $bad[] = "$like $n";
                        }
                    }
                }
            }
        }
        return $bad;
    })());

    $why = fn (string $v) => watchLikeNo(fn () => watchmanLikeClean($v));
    same('placeholder refused: only *, nothing or too little before it; five characters are enough', array_fill(0, 5, 'watch_like_short') + [5 => null],
        array_map($why, ['*', '**', '*view', 'plex*', ' db-* ', 'plex-*']));
    same('placeholder refused: no * at all, characters no container\'s name has, what a regular expression or a path would need',
        ['watch_like_star', 'watch_like_star'] + array_fill(2, 8, 'watch_like_bad'),
        array_map($why, ['backup-view', '', 'backup/view*', 'backup[ab]*', 'backup?view*', 'backup\\d*', 'backup^view*', '-backup-*', "backup\n*x", 'backup|x*']));
    same('placeholder: ** is one *, the ends trimmed; 100 characters at most', ['backup-*-x*', null, 'watch_like_bad'],
        [watchmanLikeClean(' backup-**-x*** '), $why(str_repeat('a', 99) . '*'), $why(str_repeat('a', 100) . '*')]);

    // the suggestion: only a help, never too wide
    same('suggestion: up to the first part made by a machine — a hash, a time, a number of four digits',
        ['backup-view-*', 'backup-view-*', 'gitlab-runner-*', 'media.export.*'],
        array_map('watchmanLikeGuess', ['backup-view-3f9c21-20261230T021500', 'backup-view-20261230-021500', 'gitlab-runner-48213', 'media.export.a1b2c3d4e5']));
    same('suggestion: nothing looks made by a machine, or too little is left before it — the whole name and a *, never the first word alone',
        ['nextcloud-cron*', 'nginx-3f9c21aa*', 'immich-postgres16*', 'worker-3-1*'],
        array_map('watchmanLikeGuess', ['nextcloud-cron', 'nginx-3f9c21aa', 'immich-postgres16', 'worker-3-1']));
    same('suggestion: never one that also fits a container he knows from another series', ['backup-view-*', 'backup-view-3f9c21*'],
        [watchmanLikeGuess('backup-view-3f9c21', ['backup-view-77aa01', 'plex']), watchmanLikeGuess('backup-view-3f9c21', ['backup-view-server', 'plex'])]);
    same('suggestion: none for a name too short for any placeholder', '', watchmanLikeGuess('db'));
    $wide = [];
    foreach (['a-1234', 'db-20261230', 'x_y_3f9c21aa', 'app.v2.99999', 'web-0001-0002', str_repeat('n', 120), 'plex'] as $n) {
        $g = watchmanLikeGuess($n);
        if ($g !== '' && (!watchmanLikeOk($g) || !watchmanLikeMatch($g, $n) || strpos($g, '*') < min(WATCH_LIKE_GUESS, strlen($n)))) {
            $wide[] = "$n: $g";
        }
    }
    same('suggestion: always one he would take, fitting its own name', [], $wide);

    // the rule's shape: exactly this one, else it lets nothing through
    $rule = ['id' => 'r0123456789', 'cat' => 'container', 'kinds' => WATCH_LIKE_KINDS, 'on' => ['like' => 'backup-view-*'], 'at' => 1, 'rights' => [WATCH_LIKE_SOCK]];
    $ok = fn (array $r) => watchmanRuleShaped($r) !== null;
    same('rule: applied in its shape; without its rights, with rights that are none, on another area\'s or a narrower name it lets nothing through',
        [true, false, false, false, false, false, false],
        [$ok($rule), $ok(array_diff_key($rule, ['rights' => 1])), $ok(['rights' => ['--anything']] + $rule), $ok(['rights' => 'x'] + $rule),
         $ok(['cat' => 'host', 'kinds' => ['listen_new']] + $rule), $ok(['on' => ['like' => 'db*']] + $rule), $ok(['on' => ['like' => 'backup-view-**']] + $rule)]);
    $raw = ['v' => 1, 'rules' => [$rule, ['on' => ['like' => 'backup-view-*', 'image' => 'x']] + $rule]];
    same('rules.json: a shape he doesn\'t know — as 2.1.0 meets this one — is not applied (louder), and stays in the file',
        [1, 2], [count(watchmanRules($raw)['rules']), count($raw['rules'])]);
    $many = array_map(fn ($i) => "--cap-add=CAP$i", range(1, WATCH_LIKE_RIGHTS));
    same('rights: sorted, each once; more than a rule holds — none; the most a rule holds stays small in the night shift\'s copy', [['--privileged', '-p 80:80/tcp'], true, null, null, true],
        [watchmanLikeRights(['-p 80:80/tcp', '--privileged', '--privileged']), watchmanLikeRights($many) !== null, watchmanLikeRights([...$many, '--privileged']),
         watchmanLikeRights(array_map(fn ($i) => '--device=/dev/' . str_repeat('x', 100) . $i, range(1, 40))),
         WATCH_RULES_CAT * WATCH_LIKE_BYTES <= WATCH_RULES_COPY_KNOWN]);

    // the page's own check and match give the agent's answers (tests/watchbook.js with these cases); its smallest length and characters the same
    $clean = ['*', '**', 'plex*', 'plex-*', ' backup-**-x*** ', 'backup', '', 'backup/view*', 'backup[ab]*', 'backup\\d*', '-backup-*', "backup\n*", str_repeat('a', 99) . '*', str_repeat('a', 100) . '*', '.back*', 'a b+(1)*'];
    $fits = [];
    foreach (['photo-*', 'photo-*-view', 'photo-*-a-*-b', 'abcde*de', 'media.v1*', 'media+*x', 'media(1)*', 'photo-*o*'] as $l) {
        foreach (['photo-', 'photo-1-view', 'photo-view', 'photo-1-a-2-b', 'photo-1-a-b', 'abcde', 'abcdede', 'media.v1', 'mediaxv1', 'mediaax', 'media+ax', 'media(1)', 'photo-oo', 'Photo-1', ''] as $n) {
            $fits[] = [$l, $n];
        }
    }
    $node = testsNode();
    if ($node === '') {
        check('page: node is missing here - its match not compared', true);
    } else {
        $tmp = hardeningTmp('watch-like');
        file_put_contents("$tmp/cases.json", json_encode(['clean' => $clean, 'fits' => $fits]));
        $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(OFFICE_DIR . '/tests/watchbook.js') . ' ' . escapeshellarg(OFFICE_WEB . '/desks/watchman/desk.js') . ' '
            . escapeshellarg("$tmp/cases.json") . ' 2>&1');
        same('page: typed, it says what the agent says — taken as the same, or refused for the same reason; and it fits exactly the names the agent\'s fits',
            ['clean' => array_map(function ($v) { try { return watchmanLikeClean($v); } catch (Problem $p) { return "! $p->key"; } }, $clean), 'fits' => array_map(fn ($c) => watchmanLikeMatch(...$c), $fits)],
            json_decode($raw, true) ?? $raw);
        hardeningRm($tmp);
    }
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/watchman/desk.js');
    check('page: the same smallest length and characters as the agent\'s', str_contains($js, 'const LIKE_MIN = ' . WATCH_LIKE_MIN . ';')
        && str_contains($js, 'const LIKE_CHARS = ' . substr(WATCH_LIKE_CHARS, 0, -1) . ';'));
    foreach (['en', 'de', 'it', 'fr', 'es'] as $code) {
        check("words: the help names the smallest length ($code)", (bool) preg_match('/\b' . WATCH_LIKE_MIN . '\b/', (string) (langFile(OFFICE_WEB . "/desks/watchman/lang/$code.json")['help.like_text'] ?? '')));
    }
}

/** Both ways to the rule, what each answers, what stays open; the exact exception and a second placeholder beside it; undone, lifted */
function testWatchmanLikeWays(): void
{
    $tmp = hardeningTmp('watch-like');
    $cs = ['plex' => ['image' => 'plex', 'tokens' => ['-p 32400:32400/tcp']]];
    [$paths, $data, $docker] = watchLikeServer($tmp, $cs);
    $t = strtotime('2026-12-30 02:00:00');
    $round = function () use (&$t, $paths, $data, $docker, $tmp): void {
        $t += 300;
        watchmanRound($paths, $data, 1000, $t, $docker, false, "$tmp/acks.json");
    };
    $view = fn (string $id, array $tokens = [WATCH_LIKE_SOCK]) => ["backup-view-$id" => ['image' => "tool:$id", 'tokens' => $tokens]];
    $open = fn () => array_values(array_map(fn ($e) => $e['key'], array_filter(watchmanLoad($data)['book'], 'watchmanOpen')));
    $entry = fn (string $key) => array_values(array_filter(watchmanLoad($data)['book'], fn ($e) => $e['key'] === $key && watchmanOpen($e)))[0] ?? null;
    $rules = fn () => watchmanRules(watchmanRulesRaw($data))['rules'];
    $known = fn () => watchmanLoad($data)['baseline']['containers'];
    $round();
    $cs += $view('0aa11bb-1') + $view('0aa11bb-2') + $view('0aa11bb-3', [WATCH_LIKE_SOCK, '--privileged']);
    $round();
    same('before: each name an entry of its own', ['container_new:backup-view-0aa11bb-1', 'container_new:backup-view-0aa11bb-2', 'container_new:backup-view-0aa11bb-3'], $open());

    // at the entry
    $e1 = $entry('container_new:backup-view-0aa11bb-1');
    $st = watchmanPageState($data, $t, false);
    $offers = array_values(array_filter($st['book'], fn ($e) => $e['id'] === $e1['id']))[0]['offers'];
    same('at the entry: the suggestion first, with all this container\'s rights and how many open entries it would answer; «exactly this» beside it',
        [['like', 'backup-view-*', [WATCH_LIKE_SOCK], 2], ['key', null, null, 1]],
        array_map(fn ($o) => [$o['type'], $o['on']['like'] ?? null, $o['rights'] ?? null, $o['covers']], $offers));
    $order = fn (string $n) => array_column(watchmanRuleOffers(watchmanEntry('container_new', "container_new:$n", $t, ['name' => $n, 'image' => 'x', 'tokens' => [WATCH_LIKE_SOCK]]), []), 'type');
    same('… for a name that doesn\'t look made by a machine: after «exactly this»; for one no placeholder can be made of: not at all', [['key', 'like'], ['key', 'like'], ['key']],
        [$order('mailserver'), $order(str_repeat('n', 120)), $order('db')]);
    $add = fn (string $v, ?array $rights, ?string $id = null) => watchmanRuleLike($id ?? $e1['id'], $v, $rights, false, $data, $t, false);
    same('at the entry, refused: not fitting it, other rights than the page showed (fewer, more, none), only *, an entry that isn\'t open; by the common way without its rights',
        ['watch_like_other', 'watch_like_changed', 'watch_like_changed', 'watch_like_changed', 'watch_like_short', 'watch_gone', 'bad_request'],
        [watchLikeNo(fn () => $add('backup-copy-*', [WATCH_LIKE_SOCK])), watchLikeNo(fn () => $add('backup-view-*', [])),
         watchLikeNo(fn () => $add('backup-view-*', [WATCH_LIKE_SOCK, '--privileged'])), watchLikeNo(fn () => $add('backup-view-*', null)),
         watchLikeNo(fn () => $add('*', [WATCH_LIKE_SOCK])), watchLikeNo(fn () => $add('backup-view-*', [WATCH_LIKE_SOCK], 'w0000000000')),
         watchLikeNo(fn () => watchmanRuleAdd($e1['id'], 'like', true, $data, $t, false))]);
    same('… and nothing was written', [[], 3], [$rules(), count($open())]);
    $r = $add('backup-view-*', [WATCH_LIKE_SOCK]);
    same('at the entry: both with these rights are done at once, the privileged one stays open; the rule holds the rights',
        [2, ['container_new:backup-view-0aa11bb-3'], ['like' => 'backup-view-*'], [WATCH_LIKE_SOCK], $e1['id']],
        [$r['noted'], $open(), $rules()[0]['on'], $rules()[0]['rights'], $rules()[0]['from']]);
    $round();
    $e3 = $entry('container_new:backup-view-0aa11bb-3');
    same('the one that stays open says what it has more than the placeholder allows; nothing new came of the others',
        [['container_new:backup-view-0aa11bb-3'], 'backup-view-*', ['--privileged'], 1], [$open(), $e3['p']['like'] ?? null, $e3['p']['more'] ?? null, count($rules())]);

    // undone: as before
    watchmanRuleRemove($r['rule'], true, $data, false);
    $round();
    same('undone: all three are open again, each once', [3, 3, []], [count($open()), count(array_unique($open())), $rules()]);

    // by hand in his setup: the rights of the open entries it fits, as shown — or fewer
    $hand = fn (string $v, ?array $rights) => watchmanRuleHand('container', 'like', $v, '', false, $data, $t, false, rights: $rights);
    same('in his setup, refused: a right no open entry has', 'watch_like_changed', watchLikeNo(fn () => $hand('backup-view-*', [WATCH_LIKE_SOCK, '--pid=host'])));
    $r = $hand('backup-view-*', [WATCH_LIKE_SOCK]);
    same('in his setup: what the page showed is allowed, the one with more rights stays open', [2, ['container_new:backup-view-0aa11bb-3'], 'hand'], [$r['noted'], $open(), $rules()[0]['from']]);

    // answered at the entry that stayed open: the same placeholder is widened, not made twice; undone, only that step
    $wide = $add('backup-view-*', ['--privileged', WATCH_LIKE_SOCK], $e3['id']);
    same('the same placeholder again: one rule, its rights widened, the last one done', [1, $r['rule'], ['--privileged', WATCH_LIKE_SOCK], 1, []],
        [count($rules()), $wide['rule'], $rules()[0]['rights'], $wide['noted'], $open()]);
    $t += 1;
    watchmanRuleRemove($wide['rule'], true, $data, false);
    same('undone: the rule from before is there with its rights, only the last entry open again', [[[WATCH_LIKE_SOCK]], ['container_new:backup-view-0aa11bb-3']], [array_column($rules(), 'rights'), $open()]);
    $round();
    same('… and it stays so after the next round', ['container_new:backup-view-0aa11bb-3'], $open());

    // a second placeholder that overlaps, and an exact exception: each works for itself
    unset($cs['backup-view-0aa11bb-3']);
    $cs += $view('9cc-1', ['--cap-add=NET_ADMIN']) + ['tunnel' => ['image' => 'x', 'tokens' => ['--cap-add=NET_ADMIN']]];
    watchmanRuleHand('container', 'new', 'tunnel', '', false, $data, $t, false);
    $round();
    same('beside it: an exact exception still lets its container through; another right of the series is told', ['container_new:backup-view-0aa11bb-3', 'container_new:backup-view-9cc-1'], $open());
    $two = $add('backup-view-9*', ['--cap-add=NET_ADMIN'], $entry('container_new:backup-view-9cc-1')['id']);
    $cs += $view('9dd-2') + $view('9ee-3', ['--cap-add=NET_ADMIN']) + $view('9ff-4', ['--cap-add=NET_ADMIN', WATCH_LIKE_SOCK]);
    $round();
    same('two that overlap: a container passes when one of them allows all its rights — never by adding both up', ['container_new:backup-view-0aa11bb-3', 'container_new:backup-view-9ff-4'], $open());
    watchmanRuleRemove($two['rule'], false, $data, false);
    $round();
    same('one of the two lifted: what only it had let in is told, the other\'s stay quiet',
        ['container_new:backup-view-0aa11bb-3', 'container_new:backup-view-9cc-1', 'container_new:backup-view-9ee-3', 'container_new:backup-view-9ff-4'], (function ($x) { sort($x); return $x; })($open()));
    watchmanRuleRemove($r['rule'], false, $data, false);
    $round();
    check('the other lifted too: every one still there is told', !array_diff(array_map(fn ($n) => "container_new:$n", preg_grep('/^backup-view-/', array_keys($cs))), $open()), implode(' ', $open()));
    same('… plex and the exact exception stay as they were', [false, false, true], [in_array('container_new:plex', $open(), true), in_array('container_new:tunnel', $open(), true), isset($known()['plex'])]);
    hardeningRm($tmp);
}

/** In real rounds: names that come and go in silence, one more right told (a new one, a known one), what comes before a rule */
function testWatchmanLikeRounds(): void
{
    $tmp = hardeningTmp('watch-like');
    $cs = [];
    [$paths, $data, $docker] = watchLikeServer($tmp, $cs);
    file_put_contents("$tmp/notify", "#!/bin/bash\necho \"\$@\" >> " . escapeshellarg("$tmp/told") . "\n");
    chmod("$tmp/notify", 0755);
    $envBefore = getenv('OFFICE_NOTIFY_BIN');
    putenv("OFFICE_NOTIFY_BIN=$tmp/notify");
    $told = fn () => substr_count((string) @file_get_contents("$tmp/told"), ' -l /');
    $t = strtotime('2026-12-30 02:00:00');
    $round = function (int $by = 300) use (&$t, $paths, $data, $docker, $tmp): void {
        $t += $by;
        watchmanRound($paths, $data, 1000, $t, $docker, true, "$tmp/acks.json");
    };
    $book = fn () => watchmanLoad($data)['book'];
    $open = fn () => array_values(array_map(fn ($e) => $e['key'], array_filter($book(), 'watchmanOpen')));
    $lines = fn () => array_values(array_filter($book(), fn ($e) => $e['key'] === 'container_new:backup-view-*'));
    $hits = fn () => array_sum(array_column(watchmanLoad($data)['state']['rule_hits'] ?? [], 'n'));
    $view = fn (string $id, array $tokens = [WATCH_LIKE_SOCK]) => ['image' => "tool:$id", 'tokens' => $tokens];
    $hand = fn (string $v) => watchmanRuleHand('container', 'like', $v, '', false, $data, $t, false);
    $round();

    // made in the setup while nothing is open: no rights yet — the first one with rights is told, and answered there
    $r = $hand('backup-view-*');
    $cs = ['backup-view-aa-1' => $view('1', ['-p 80/tcp']), 'backup-view-aa-2' => $view('2')];
    $round();
    $e = array_values(array_filter($book(), 'watchmanOpen'));
    same('made without an open entry: it allows no special right — one without passes, the first with one is told and says why', [[], ['container_new:backup-view-aa-2'], 1, [WATCH_LIKE_SOCK]],
        [watchmanRules(watchmanRulesRaw($data))['rules'][0]['rights'], $open(), $told(), $e[0]['p']['more'] ?? null]);
    check('the notification says it too, in words', str_contains((string) file_get_contents("$tmp/told"), 'backup-view-*') && !str_contains((string) file_get_contents("$tmp/told"), 'like.more'), (string) file_get_contents("$tmp/told"));
    watchmanRuleLike($e[0]['id'], 'backup-view-*', [WATCH_LIKE_SOCK], false, $data, $t, false);
    $round();
    same('answered: quiet, and no line of it told', [[], 1], [$open(), $told()]);

    // new names, another image: silence, one line
    foreach (['3', '4', '5'] as $i) {
        $cs = ["backup-view-b$i-20261230T02150$i" => $view($i)];
        $round();
        $round();
    }
    same('new names of the series, each another image, each there for two rounds: nothing open, nothing told, one line with a count, a hit each',
        [[], 1, 1, 3, 3, ['backup-view-b3-20261230T021503', 'backup-view-b4-20261230T021504', 'backup-view-b5-20261230T021505'], 'container_like'],
        [$open(), $told(), count($lines()), $lines()[0]['count'], $hits(), $lines()[0]['p']['names'], watchmanEntryVariant($lines()[0])]);
    $cs = [];
    $round();
    $round();
    same('gone: no entry, and he keeps none of their names', [[], []], [$open(), array_keys(watchmanLoad($data)['baseline']['containers'])]);

    // a new one with more rights: told, its name to the stranger's
    $cs = ['backup-view-stranger' => $view('evil', [WATCH_LIKE_SOCK, '--privileged'])];
    $round(4000);
    same('a stranger takes such a name and is privileged: open and told, never known', [['container_new:backup-view-stranger'], 2, false],
        [$open(), $told(), isset(watchmanLoad($data)['baseline']['containers']['backup-view-stranger'])]);
    watchmanAck(array_values(array_filter($book(), 'watchmanOpen'))[0]['id'], $data, $t, false);

    // one he let in gains a right while it is there: told as what it is
    foreach (['--privileged' => 'container_privileged', '--network=host' => 'container_host', '--cap-add=SYS_ADMIN' => 'container_rights', '--device=/dev/fuse' => 'container_rights',
              '-v /' => 'container_rights', '-p 8080:80/tcp' => 'container_ports'] as $right => $kind) {
        $n = 'backup-view-gain-' . substr(md5($right), 0, 6);
        $cs = [$n => $view('x')];
        $round();
        $before = $open();
        $cs = [$n => $view('x', [WATCH_LIKE_SOCK, $right])];
        $round();
        $x = array_values(array_filter($book(), fn ($e) => watchmanOpen($e) && $e['key'] === "$kind:$n"))[0] ?? [];
        same("one he let in gets $right: silent before, then told as $kind with what is more than allowed", [[], [$right], [$right]], [$before, $x['p']['tokens'] ?? null, $x['p']['more'] ?? null]);
        watchmanAck((string) ($x['id'] ?? ''), $data, $t, false);
    }

    // a right taken away is the new normal; back within what is allowed, silent
    $cs = ['backup-view-c1' => $view('c', [])];
    $round();
    $cs = ['backup-view-c1' => $view('c')];
    $round();
    same('one without the right gets it — it is among the allowed: silent', [], $open());

    // privileged allowed: his advice on privileged containers leaves them out, others not
    $rules = [['on' => ['like' => 'backup-view-*'], 'rights' => ['--privileged'], 'kinds' => WATCH_LIKE_KINDS]];
    same('advice «privileged»: those a placeholder allows it are intended — only when it allows it, only those it fits', [['privileged' => ['backup-view-1' => true]], []],
        [watchmanPostureIntended($rules, ['backup-view-1', 'plex']), watchmanPostureIntended([['rights' => []] + $rules[0]], ['backup-view-1'])]);

    // before any rule: the same as a serious incident, a chain forming
    $rule = watchmanRules(watchmanRulesRaw($data))['rules'][0];
    $try = function (array $book, array $inc) use ($rule, $t): array {
        $b = ['containers' => []];
        $s = [];
        watchmanRulesApply($book, [], $b, ['containers' => ['backup-view-z' => ['tokens' => [WATCH_LIKE_SOCK]]]], ['rules' => [$rule], 'off' => [], 'known' => []], $inc, $s, $t);
        return [array_values(array_map(fn ($e) => $e['key'], array_filter($book, 'watchmanOpen'))), array_keys($b['containers'])];
    };
    $z = watchmanEntry('container_new', 'container_new:backup-view-z', $t, ['name' => 'backup-view-z', 'image' => 'x', 'tokens' => [WATCH_LIKE_SOCK]]);
    $ip = watchmanEntry('login_new_ip', 'login_new_ip:203.0.113.9', $t, ['ip' => '203.0.113.9', 'users' => ['root'], 'services' => ['ssh:password']]);
    same('never let through: the same as a serious incident marked after the rule, one of a chain forming — alone it passes',
        [[['container_new:backup-view-z'], []], [['container_new:backup-view-z', 'login_new_ip:203.0.113.9'], []], [[], ['backup-view-z']]],
        [$try([$z + ['again' => 'i1']], ['i1' => $rule['at'] + 5]), $try([$z, $ip], []), $try([$z], [])]);

    // the actions, as the page sends them
    $acts = desks()['watchman']['actions'] ?? [];
    same('the actions read their fields: rights that are no list, none of his flags — refused before anything is looked up', ['bad_request', 'bad_request', 'missing_field'],
        [watchLikeNo(fn () => $acts['rule_add'](['id' => 'w0123456789', 'type' => 'like', 'value' => 'backup-view-*', 'rights' => 'x'])),
         watchLikeNo(fn () => $acts['rule_hand'](['cat' => 'container', 'type' => 'like', 'value' => 'backup-view-*', 'rights' => ['rm -rf']])),
         watchLikeNo(fn () => $acts['rule_add'](['id' => 'w0123456789', 'type' => 'like']))]);
    $envBefore === false ? putenv('OFFICE_NOTIFY_BIN') : putenv("OFFICE_NOTIFY_BIN=$envBefore");
    hardeningRm($tmp);
}

/** A year with five new names a day: his files and lists after it are as big as after the first month — with every container shown too */
function testWatchmanLikeYear(): void
{
    $tmp = hardeningTmp('watch-like');
    $cs = ['plex' => ['image' => 'plex', 'tokens' => []]];
    [$paths, $data, $docker] = watchLikeServer($tmp, $cs);
    $t0 = strtotime('2026-01-01 03:00:00');
    $round = fn (int $t) => watchmanRound($paths, $data, 1000, $t, $docker, false, "$tmp/acks.json");
    $round($t0 - 600);
    watchmanRulesChange($data, fn (array $raw, array $d) => [['set' => ['container' => ['plain' => true]]] + $raw, null, null]);        // «a new container without special rights: show it too»
    $cs['backup-view-first'] = ['image' => 'x', 'tokens' => [WATCH_LIKE_SOCK]];
    $round($t0 - 300);
    $e = array_values(array_filter(watchmanLoad($data)['book'], 'watchmanOpen'))[0];
    watchmanRuleLike($e['id'], 'backup-view-*', [WATCH_LIKE_SOCK], false, $data, $t0 - 200, false);
    unset($cs['backup-view-first']);
    $flow = ['containers' => ['plex' => ['seen' => 0, 'last' => 0]]];
    $likes = watchmanLikes(watchmanRules(watchmanRulesRaw($data))['rules']);
    $bf = ['ack' => [], 'smb_users' => [], 'smb_clients' => []];
    $size = function () use ($data, &$flow): array {
        $l = watchmanLoad($data);
        $names = watchmanPageState($data, null, false)['hand_names'];
        $journal = (int) array_sum(array_map(fn ($f) => count(file($f) ?: []), glob("$data/" . WATCH_JOURNAL_DIR . '/*.jsonl') ?: []));
        return ['known' => count($l['baseline']['containers']), 'book' => count($l['book']), 'suggested' => count(((array) $names)['container'] ?? []), 'hits' => count($l['state']['rule_hits'] ?? []),
                'rules' => count(watchmanRulesRaw($data)['rules']), 'answers' => count(watchmanRulesRaw($data)['known'] ?? []), 'journal' => $journal, 'flow' => count($flow['containers'])];
    };
    // every file of his, whatever it is for: a list nobody thought of would show here
    $files = function () use ($data): array {
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($data, FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[substr($f->getPathname(), strlen($data) + 1)] = $f->getSize();
        }
        ksort($out);
        return $out;
    };
    $month = null;
    $open = 0;
    $most = 0;
    for ($day = 0; $day < 365; $day++) {
        $t = $t0 + $day * 86400;
        for ($i = 0; $i < 5; $i++) {
            // four with the socket, one plain
            $n = 'backup-view-' . substr(md5("$day/$i"), 0, 8) . '-' . date('Ymd\THis', $t + $i);
            $cs[$n] = ['image' => "x:$day", 'tokens' => $i < 4 ? [WATCH_LIKE_SOCK] : []];
            $flow['containers'][$n] = ['seen' => $t, 'last' => $t, 'h' => [], 'o' => []];
        }
        $round($t);
        $cs = ['plex' => $cs['plex']];
        $flow['containers']['plex']['seen'] = $t;
        watchmanLikeFlow($flow, $likes, $cs, $t);
        watchmanFlowTidy($bf, $flow, $t);
        $most = max($most, count($flow['containers']));
        $round($t + 600);
        $open += count(array_filter(watchmanLoad($data)['book'], 'watchmanOpen'));
        if ($day === 29) {
            $month = $size();
            $bytes = $files();
        }
    }
    $year = $size();
    $bytesYear = $files();
    same('a year, 1825 names: none of them ever open', 0, $open);
    same('a year: he knows one container (plex), as after a month; no list is longer than then', [], array_keys(array_filter($year, fn ($n, $k) => $n > $month[$k], ARRAY_FILTER_USE_BOTH)));
    same('… namely: one known container, the names suggested, one rule, its one count, no answers kept', [1, 1, 1, 1, 0], [$year['known'], $year['suggested'], $year['rules'], $year['hits'], $year['answers']]);
    check("… the book holds a handful of lines ({$year['book']}), his history too ({$year['journal']}), the data flow never more than two days' names ($most)", $year['book'] <= 5 && $year['journal'] <= 5 && $most <= 11,
        json_encode([$month, $year, $most]) ?: '');
    // (a count gets a digit more; the two days end on containers there or gone)
    check('… none of his files is bigger than after a month, none came: ' . array_sum($bytes) . ' bytes, now ' . array_sum($bytesYear),
        isset($bytes['baseline.json'], $bytes['book.json'], $bytes['state.json']) && !array_filter($bytesYear, fn ($n, $f) => $n > ($bytes[$f] ?? 0) + 60, ARRAY_FILTER_USE_BOTH), json_encode([$bytes, $bytesYear]) ?: '');
    $line = array_values(array_filter(watchmanLoad($data)['book'], fn ($e) => $e['key'] === 'container_new:backup-view-*'))[0] ?? [];
    $plain = array_values(array_filter(watchmanLoad($data)['book'], fn ($e) => $e['key'] === 'container_plain:backup-view-*'))[0] ?? [];
    same('… and he can still say how often: 1460 with the right, 365 without, the last ten names', [1460, 365, WATCH_LIKE_NAMES, 'container_plain_like'],
        [$line['count'] ?? null, $plain['count'] ?? null, count($line['p']['names'] ?? []), watchmanEntryVariant($plain + ['kind' => ''])]);
    hardeningRm($tmp);
}
