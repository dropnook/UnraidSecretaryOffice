<?php
declare(strict_types=1);

/*
 * Wish 24 (2.0.3): Ms. Moverelli tells files apart by size (two ages, «never»), leaves files with certain endings or names
 * always on the pool, and says why each file goes. Required by tests/run.php; its part is `moverellisize`. The only
 * command a name in here holds is `touch hit`, in the test's own folder.
 */

/**
 * A server in a folder: pool «cache», disk1, a move and a zfs of the tests' own; find, sort and stat write down their
 * arguments ($t/calls). $files: share/name => [bytes, days old (mtime)] or ['->', target]. Returns [folder, run(real, args), look]
 */
function moSizeTree(array $files, string $ini, int $size = 1 << 40, array $cfg = [], bool $paced = false): array
{
    $t = hardeningTmp('mo-size');
    foreach (['mnt/cache', 'mnt/disk1', 'bin', 'shares', 'cwd'] as $d) {
        @mkdir("$t/$d", 0700, true);
    }
    foreach (array_unique(array_map(fn ($f) => explode('/', (string) $f)[0], array_keys($files))) as $s) {
        @mkdir("$t/mnt/user/$s", 0700, true);
        file_put_contents("$t/shares/$s.cfg", "shareUseCache=\"" . ($cfg[$s] ?? 'yes') . "\"\nshareCachePool=\"cache\"\n");
    }
    foreach ($files as $rel => [$bytes, $days]) {
        $rel = (string) $rel;
        $f = "$t/mnt/" . (($cfg[explode('/', $rel)[0]] ?? 'yes') === 'prefer' ? 'disk1' : 'cache') . "/$rel";
        @mkdir(dirname($f), 0700, true);
        if ($paced) {
            usleep(1100000);
        }
        if ($bytes === '->') {
            symlink((string) $days, $f);
        } else {
            file_put_contents($f, str_repeat('x', $bytes));
            touch($f, (int) (time() - $days * 86400));
        }
    }
    file_put_contents("$t/bin/move", "#!/bin/bash\nwhile IFS= read -r f; do case \"\$f\" in \"\$R\"/cache/*) to=\"\$R/disk1/\${f#\"\$R\"/cache/}\";; *) to=\"\$R/cache/\${f#\"\$R\"/disk1/}\";; esac\n"
        . "[[ -d \"\$f\" && ! -L \"\$f\" ]] && { mkdir -p \"\$to\" && rmdir \"\$f\" 2>/dev/null; continue; }; mkdir -p \"\${to%/*}\" && mv \"\$f\" \"\$to\"; done\nexit 0\n");
    file_put_contents("$t/bin/zfs", "#!/bin/bash\n[[ \"\$*\" == 'list -H -o name '* ]] && { echo tank; exit 0; }\nu=\$(/usr/bin/find \"\$R/cache\" -type f -printf '%s\\n' | awk '{s+=\$1} END {print s+0}'); echo \"\$u \$(( ZSIZE - u ))\"\n");
    foreach (['find', 'sort'] as $b) {
        file_put_contents("$t/bin/$b", "#!/bin/bash\n{ printf '%q ' $b \"\$@\"; echo; } >> \"\$CALLS\"\nexec /usr/bin/$b \"\$@\"\n");
    }
    foreach (glob("$t/bin/*") ?: [] as $b) {
        chmod($b, 0755);
    }
    file_put_contents("$t/ini", "[GLOBAL]\nage_stat=mtime\n$ini\n");
    $env = ['CUSTOMMOVER_INI' => "$t/ini", 'CUSTOMMOVER_SHARES_DIR' => "$t/shares", 'CUSTOMMOVER_MNT' => "$t/mnt", 'CUSTOMMOVER_LOG' => "$t/log", 'CUSTOMMOVER_LOCK' => "$t/lock",
            'CUSTOMMOVER_STATUS' => "$t/st.json", 'CUSTOMMOVER_ZFS' => "$t/bin/zfs", 'CUSTOMMOVER_MOVER_BIN' => "$t/bin/move", 'CUSTOMMOVER_IGNORE_MOVER' => '1', 'CUSTOMMOVER_SETTLE' => '0',
            'R' => "$t/mnt", 'ZSIZE' => (string) $size, 'CALLS' => "$t/calls", 'PATH' => "$t/bin:/usr/local/bin:/usr/bin:/bin", 'LANG' => 'C.UTF-8'];     // the language as moverelliJob() sets it
    $run = function (array $args = [], array $more = []) use ($t, $env): array {
        @unlink("$t/calls");
        @unlink("$t/log");
        [$exit, $out] = runEnv(['bash', '-c', 'cd "$1" && shift && exec bash "$@"', 'x', "$t/cwd", OFFICE_DIR . '/smartmover/custommover_run.sh', ...$args], $more + $env, 60);
        return [$exit, readJson("$t/st.json") ?? [], (string) $out];
    };
    $on = function (string $where) use ($t): array {
        $out = [];
        $base = "$t/mnt/$where";
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[] = substr((string) $f, strlen($base) + 1);
        }
        sort($out, SORT_STRING);
        return $out;
    };
    return [$t, $run, $on];
}

/** The dry run's files in its order */
function moSizeDry(string $t): array
{
    return array_map(fn ($l) => basename(trim(substr($l, strpos($l, ']') + 1))),
        array_values(array_filter(explode("\n", (string) file_get_contents("$t/log")), fn ($l) => str_starts_with($l, '[DRY-RUN]     '))));
}

/** The switch off, or its keys missing: the same find and sort calls as 2.0.2 made, the same order */
function testMoverelliSizeOff(): void
{
    $files = ['Docs/a' => [100, 50], 'Docs/b' => [300, 40], 'Docs/c' => [100, 3], 'Docs/d' => [300, 2]];
    $calls = [];
    foreach (['none' => '', 'no' => "\nage_by_size=no\nsize_limit_bytes=200\nmin_age_small=1\nmin_age_large=1", 'empty' => "\nkeep_ext=\nkeep_names="] as $k => $more) {
        [$t, $run, $on] = moSizeTree($files, "min_age=30\nmove_when_used_above=10$more", 1000);
        $run();
        $calls[$k] = [preg_replace('/(@|\/tmp\.)\w+/', '$1N', str_replace($t, 'T', (string) file_get_contents("$t/calls"))), moSizeDry($t), str_replace($t, 'T', $run(['--list-shares'])[2])];
        hardeningRm($t);
    }
    $never = "-false -o -name .uso-jack-copy-\\* -o -name ..uso-jack-copy-\\*";
    check('size off: find is called exactly as 2.0.2 called it - the age, the excludes, nothing of sizes or names', str_contains($calls['none'][0],
        "find T/mnt/cache/Docs \\( $never \\) -prune -o \\( -type f -o -type l \\) -mmin +43200 -print0")
        && !str_contains($calls['none'][0], '-size') && !str_contains($calls['none'][0], '-iname'), $calls['none'][0]);
    check('size off: … and the fill sorts as 2.0.2 did', str_contains($calls['none'][0], "\nsort -z -t $'\\t' -k1\\,1n -k5 "), json_encode($calls['none'][0]));
    same('size off: … age_by_size=no with the other keys there, and empty keep keys: every call, the order and the list the same', [$calls['none'], $calls['none']], [$calls['no'], $calls['empty']]);
}

/** Two ages: in bytes, exactly on the limit is large, a link is small, every odd name; dry run and run the same; the reasons */
function testMoverelliSizeAges(): void
{
    $odd = ["it's.mkv", 'a b.mkv', 'a [1080p].mkv', 'st*r.mkv', 'Müller.mkv', '-size.mkv', '$(touch hit).mkv'];
    $files = ['Docs/at' => [2000, 10], 'Docs/under' => [1999, 10], 'Docs/under-old' => [1999, 40], 'Docs/new' => [2000, 1], 'Docs/link' => ['->', '/nowhere'], "Docs/new\nline.mkv" => [3000, 10]];
    foreach ($odd as $n) {
        $files["Docs/x/$n"] = [2500, 10];
    }
    $ini = "min_age=99\nage_by_size=yes\nsize_limit_bytes=2000\nmin_age_small=30\nmin_age_large=7";
    [$t, $run, $on] = moSizeTree($files, $ini);
    $run();
    $dry = moSizeDry($t);
    [$exit, $st] = $run(['--run'], ['CUSTOMMOVER_STOP' => "$t/stop"]);
    $gone = array_map('basename', $on('disk1'));
    $want = [...$odd, 'at', 'under-old'];
    sort($want, SORT_STRING);
    sort($gone, SORT_STRING);
    sort($dry, SORT_STRING);
    same('size ages: from the limit on after 7 days, below it after 30 - on the limit is large, a byte less small, a link small, a line break left', [0, $want, $want], [$exit, $gone, $dry]);
    check('size ages: … a name is only ever a name', !file_exists("$t/cwd/hit"));
    $why = array_column($st['recent'] ?? [], 'why', 'name');
    same('size ages: … each with its reason', ['large:7', 'small:30', 'large:7'], [$why['Docs/at'] ?? null, $why['Docs/under-old'] ?? null, $why["Docs/x/it's.mkv"] ?? null]);
    hardeningRm($t);
    // «never» for the small ones, 0 days for the large; the links stay with the small; a share's own rule, one with an age of its own, a prefer share
    [$t, $run, $on] = moSizeTree(['Docs/s' => [10, 900], 'Docs/l' => [2000, 0], 'Docs/k' => ['->', 'x'], 'Own/s' => [10, 9], 'Own/l' => [2000, 9], 'Age/s' => [10, 9], 'Age/l' => [2000, 3], 'Back/s' => [10, 0], 'Back/l' => [2000, 0]],
        "min_age=99\nage_by_size=yes\nsize_limit_bytes=2000\nmin_age_small=never\nmin_age_large=0\n[Own]\nage_by_size=yes\nsize_limit_bytes=5\nmin_age_small=never\nmin_age_large=5\n[Age]\nmin_age=5\n[Back]\nmin_age=3650\nage_by_size=yes\nsize_limit_bytes=5\nmin_age_small=never\nmin_age_large=never", 1 << 40, ['Back' => 'prefer']);
    [, $st] = $run(['--run']);
    same('size ages: «never» stays, 0 days go at once; the share\'s own rule, its own one age before the rule for all, never a prefer share',
        [['Age/s', 'Docs/l', 'Own/l', 'Own/s'], ['Age/l', 'Back/l', 'Back/s', 'Docs/k', 'Docs/s']], [$on('disk1'), $on('cache')]);
    same('size ages: … why: age, at once, a prefer share without an age says nothing', ['age:5', 'large:0', null],
        array_map(fn ($n) => array_column($st['recent'] ?? [], 'why', 'name')[$n] ?? null, ['Age/s', 'Docs/l', 'Back/s']));
    check('size ages: … the list of shares names both ages', preg_match('/Docs\s+yes .*age below 2000 bytes never, from there 0 days/', $run(['--list-shares'])[2]) === 1);
    hardeningRm($t);
    // a link longer than the limit is still small: its own length is no file's size
    [$t, $run, $on] = moSizeTree(['Docs/k' => ['->', '/nowhere-far-away'], 'Docs/l' => [10, 0]], "age_by_size=yes\nsize_limit_bytes=5\nmin_age_small=never\nmin_age_large=0");
    $run(['--run']);
    same('size ages: a link is small, however long', [['Docs/l'], ['Docs/k']], [$on('disk1'), $on('cache')]);
    hardeningRm($t);
    // newest: a file made just now is young, whatever its date
    [$t, $run, $on] = moSizeTree(['Docs/l' => [2000, 90], 'Docs/s' => [10, 90]], "age_by_size=yes\nsize_limit_bytes=2000\nmin_age_small=0\nmin_age_large=7");
    file_put_contents("$t/ini", str_replace('age_stat=mtime', 'age_stat=newest', (string) file_get_contents("$t/ini")));
    $run(['--run']);
    same('size ages, newest: made now - the large one stays though its date is old, the small one (0 days) goes', [['Docs/s'], ['Docs/l']], [$on('disk1'), $on('cache')]);
    hardeningRm($t);
}

/** Times ahead of the clock are counted for the kinds that have an age only */
function testMoverelliSizeFuture(): void
{
    $files = ['Docs/s1' => [10, -30], 'Docs/s2' => [10, -30], 'Docs/l1' => [2000, -30], 'Docs/old' => [2000, 40]];
    $r = [];
    foreach (['both' => [30, 7], 'small never' => ['never', 7], 'large at once' => [30, 0], 'none' => ['never', 'never']] as $k => [$s, $l]) {
        [$t, $run] = moSizeTree($files, "age_by_size=yes\nsize_limit_bytes=2000\nmin_age_small=$s\nmin_age_large=$l");
        $sh = $run()[1]['shares'][0] ?? [];
        $r[$k] = [$sh['files'] ?? null, $sh['future'] ?? null];
        hardeningRm($t);
    }
    same('size future: files that would go, files ahead of their time - per kind', ['both' => [1, 3], 'small never' => [1, 1], 'large at once' => [2, 2], 'none' => [0, 0]], $r);
}

/** The fill: whose turn comes first; «never» last, the oldest first among them; the same ages: the oldest first as ever; X and the room reached */
function testMoverelliSizeFill(): void
{
    // made one after the other, all within seconds: s1, l1, s2, l2 (100 and 300 bytes); X 10 % of 1000: all go, the order is what counts
    $files = ['Docs/s1' => [100, 0], 'Docs/l1' => [300, 0], 'Filme/s2' => [100, 0], 'Filme/l2' => [300, 0]];
    $r = [];
    foreach (['large sooner' => [30, 7], 'small sooner' => [7, 30], 'small never' => ['never', 30], 'both never' => ['never', 'never'], 'the same' => [30, 30]] as $k => [$s, $l]) {
        [$t, $run, $on] = moSizeTree($files, "min_age=30\nmove_when_used_above=10\nage_by_size=yes\nsize_limit_bytes=300\nmin_age_small=$s\nmin_age_large=$l", 1000, [], true);
        $run();
        $r[$k] = moSizeDry($t);
        if ($k === 'the same') {
            check('size fill: two ages that are the same - sorted by the very call of before', str_contains((string) file_get_contents("$t/calls"), ' -k1\\,1n -k5 '), json_encode((string) file_get_contents("$t/calls")));
        }
        if ($k === 'small never') {
            [, $st] = $run(['--run']);
            same('size fill: X is reached - «never» goes too when it must, reason «room»', [[], ['room']], [$on('cache'), array_values(array_unique(array_column($st['recent'] ?? [], 'why')))]);
        }
        hardeningRm($t);
    }
    same('size fill: whose turn comes first', ['large sooner' => ['l1', 'l2', 's1', 's2'], 'small sooner' => ['s1', 's2', 'l1', 'l2'], 'small never' => ['l1', 'l2', 's1', 's2'],
        'both never' => ['s1', 'l1', 's2', 'l2'], 'the same' => ['s1', 'l1', 's2', 'l2']], $r);
    // the switch just on (both ages the one of before) beside a share with an age of its own: still the oldest first
    [$t, $run] = moSizeTree($files, "min_age=30\nmove_when_used_above=10\nage_by_size=yes\nsize_limit_bytes=300\nmin_age_small=30\nmin_age_large=30\n[Docs]\nmin_age=300", 1000, [], true);
    $run();
    same('size fill: switched on without another change - the order stays, a share with an age of its own beside it', ['s1', 'l1', 's2', 'l2'], moSizeDry($t));
    hardeningRm($t);
    // only as far as X; the room for Jack Streamer the same way
    foreach (['X' => [], 'room' => ['CUSTOMMOVER_FILL_UNTIL_BYTES' => '500', 'CUSTOMMOVER_FILL_UNTIL_POOL' => 'cache']] as $k => $env) {
        [$t, $run, $on] = moSizeTree($files, 'min_age=30' . "\nmove_when_used_above=" . ($k === 'X' ? 60 : 90) . "\nage_by_size=yes\nsize_limit_bytes=300\nmin_age_small=never\nmin_age_large=30", 1000, [], true);
        [, $st] = $run(['--run'], $env);
        same("size fill: up to $k and no further - the one large file goes", [['Docs/l1'], true], [$on('disk1'), $st['shares'][0]['reached'] ?? null]);
        hardeningRm($t);
    }
}

/** What always stays: endings and names, any case, files only, never as code or option; the age rule, the fill and the agent's count see the same files */
function testMoverelliKeep(): void
{
    $stay = ['a.srt', 'B.SRT', 'c.tar.gz', 'cover.jpg', 'COVER.JPG', 'My Trailer 2.mkv', 'Über.txt', 'ÜBER.TXT', 'über.txt', "u\u{308}ber.txt", "U\u{308}BER.TXT", 'Café.md', "CAFE\u{301}.MD", 'x [1].bin', "it's.dat", '-delete', '$(touch hit)', '; touch hit'];
    $go = ['srt', 'a.srtx', 'cover.jpg.bak', 'x 1.bin', 'its.dat', 'delete', 'uber.txt', 'cafe.md', 'trailers/film.mkv', 'info/film.nf0'];
    $files = [];
    foreach ([...$stay, ...$go] as $n) {
        $files["Docs/d/$n"] = [10, 90];
        $files["Back/d/$n"] = [10, 90];
    }
    $ini = "min_age=30\nmove_when_used_above=1\nkeep_ext=srt, *.TAR.GZ,.nfo\nkeep_names=cover.jpg,*trailer*,Über.txt,Cafe\u{301}.md,x [1].bin,it's.dat,-delete,\$(touch hit),; touch hit";
    [$t, $run, $on] = moSizeTree($files, $ini, 100, ['Back' => 'prefer']);
    [$exit] = $run(['--run'], ['CUSTOMMOVER_STOP' => "$t/stop"]);
    $s = fn (array $a, string $pre) => (function () use ($a, $pre) { $a = array_map(fn ($n) => "$pre/d/$n", $a); sort($a, SORT_STRING); return $a; })();
    $cache = array_values(array_filter($on('cache'), fn ($f) => str_starts_with($f, 'Docs/')));
    same('keep: endings and names stay - however full the pool is, any case, Ü and ü, the mark in the letter or beside it (a Mac); a like name, a folder of that name goes', [0, $s($stay, 'Docs'), $s($go, 'Docs')], [$exit, $cache, $on('disk1')]);
    same('keep: … a prefer share\'s files come to the pool all the same', $s([...$stay, ...$go], 'Back'), array_values(array_filter($on('cache'), fn ($f) => str_starts_with($f, 'Back/'))));
    check('keep: … nothing of them ever ran', !file_exists("$t/cwd/hit") && !str_contains((string) file_get_contents("$t/log"), 'find:'), (string) file_get_contents("$t/log"));
    // the agent counts the same files: 18 × 10 bytes on the pool, none in its other shares
    $tests = poolLevelKeepTests("$t/ini");
    [, $out] = run(['/usr/bin/find', "$t/mnt/cache/Docs", '-type', 'f', '(', ...$tests, ')', '-printf', '%P\\0'], 20);
    $seen = array_map(fn ($n) => "Docs/$n", array_filter(explode("\0", (string) $out)));
    sort($seen, SORT_STRING);
    same('keep: … the agent counts exactly those', $cache, $seen);
    hardeningRm($t);
    foreach (['keep_ext=*' => 'is no ending', 'keep_names=a/b' => 'is no file name', "age_by_size=yes\nsize_limit_bytes=a[\$(touch hit)]\nmin_age_small=1\nmin_age_large=1" => 'size_limit_bytes must be',
              "age_by_size=yes\nsize_limit_bytes=0\nmin_age_small=1\nmin_age_large=1" => 'size_limit_bytes must be', "age_by_size=yes\nsize_limit_bytes=5\nmin_age_small=1" => 'min_age_large must be',
              "age_by_size=yes\nsize_limit_bytes=5\nmin_age_small=x[\$(touch hit)]\nmin_age_large=1" => 'min_age_small must be', 'age_by_size=maybe' => 'age_by_size must be'] as $bad => $say) {
        [$t, $run, $on] = moSizeTree(['Docs/a' => [10, 90]], "min_age=0\n$bad");
        [$exit, $st] = $run(['--run']);
        check('size values: «' . strtok($bad, "\n") . '…» ends the run, nothing moved, nothing run', $exit === 1 && $on('disk1') === [] && str_contains((string) ($st['message'] ?? ''), $say) && !file_exists("$t/cwd/hit"), json_encode([$exit, $st]));
        hardeningRm($t);
    }
    [$t, $run, $on] = moSizeTree(['Docs/a' => [10, 90], 'Two/b' => [10, 90]], "min_age=0\n[Docs]\nage_by_size=yes\nsize_limit_bytes=5\nmin_age_small=1\nmin_age_large=-1");
    $run(['--run']);
    same('size values: a share\'s own bad one leaves out that share only', [['Two/b'], ['Docs/a']], [$on('disk1'), $on('cache')]);
    hardeningRm($t);
    [$t, $run, $on] = moSizeTree(['Docs/a' => [10, 9], 'Docs/b' => [10, 7]], "age_by_size=yes\nsize_limit_bytes=0005\nmin_age_small=1\nmin_age_large=08");
    $run(['--run']);
    same('size values: «08» is eight days, never octal', [['Docs/a'], ['Docs/b']], [$on('disk1'), $on('cache')]);
    hardeningRm($t);
}

/**
 * Jack Streamer's list goes before size, age and the fill — with his «theme.mp3 always on the pool» (the owner: never compromised) as the
 * example: tiny and years old, small files due at once, the pool over the limit, «Always leave on the pool» empty. In his list both ways
 * a path may be written; and named in the field as well, his bytes are counted once, as his.
 */
function testMoverelliSizeJackList(): void
{
    $files = ['Filme/A/theme.mp3' => [50, 900], 'Filme/A/a.mkv' => [500, 900], 'Filme/B/theme.mp3' => [50, 900], 'Filme/B/ours.txt' => [50, 1], 'Filme/B/ours.mkv' => [500, 1]];
    $r = [];
    foreach (['small at once' => [0, 'never', 0], 'both at once' => [0, 0, 0], 'over the limit' => ['never', 'never', 5], 'all of it' => [0, 0, 5]] as $k => [$s, $l, $x]) {
        [$t, $run, $on] = moSizeTree($files, "min_age=0\nmove_when_used_above=$x\nage_by_size=yes\nsize_limit_bytes=100\nmin_age_small=$s\nmin_age_large=$l\nglobal_excludes=/T/list.txt", 2000);
        file_put_contents("$t/ini", str_replace('/T/', "$t/", (string) file_get_contents("$t/ini")));
        // his list as he writes it: the film, then his themes — one by the pool's path, one through /mnt/user
        file_put_contents("$t/list.txt", "$t/mnt/cache/Filme/A/a.mkv\n" . JACK_THEMES_LINE . "\n$t/mnt/cache/Filme/A/theme.mp3\n$t/mnt/user/Filme/B/theme.mp3\n");
        $run();
        $dry = moSizeDry($t);
        [$exit] = $run(['--run'], ['CUSTOMMOVER_EXCLUDES_REQUIRED' => '1', 'CUSTOMMOVER_STOP' => "$t/stop"] + ($x > 0 ? ['CUSTOMMOVER_FILL_UNTIL_BYTES' => '0', 'CUSTOMMOVER_FILL_UNTIL_POOL' => 'cache'] : []));
        $r[$k] = [$exit, $on('cache'), array_values(array_intersect($dry, ['theme.mp3', 'a.mkv']))];
        hardeningRm($t);
    }
    $his = ['Filme/A/a.mkv', 'Filme/A/theme.mp3', 'Filme/B/theme.mp3'];
    same('his list first: theme.mp3 and his film stay whatever the ages by size and the limit say, in the dry run too; only ours go', [
        'small at once' => [0, ['Filme/A/a.mkv', 'Filme/A/theme.mp3', 'Filme/B/ours.mkv', 'Filme/B/theme.mp3'], []], 'both at once' => [0, $his, []], 'over the limit' => [0, $his, []], 'all of it' => [0, $his, []]], $r);

    // theme.mp3 in the field as well: the pool's parts add up, his share of it and what of it is themes stay the same
    $t = hardeningTmp('mo-keep-his');
    foreach (['mnt/cache/Filme/A', 'mnt/cache/Filme/B', 'shares', 'bin'] as $d) {
        @mkdir("$t/$d", 0700, true);
    }
    file_put_contents("$t/shares/Filme.cfg", "shareUseCache=\"yes\"\nshareCachePool=\"cache\"\n");
    foreach (['A/theme.mp3' => 100, 'B/theme.mp3' => 60, 'A/a.mkv' => 300, 'B/ours.mp3' => 40, 'B/ours.mkv' => 200] as $f => $kb) {
        file_put_contents("$t/mnt/cache/Filme/$f", random_bytes($kb * 1024));
    }
    $k = 1024;
    file_put_contents("$t/bin/zfs", "#!/bin/bash\nprintf 'cache\\t%d\\t%d\\t%d\\t0\\n' " . 800 * $k . ' ' . 200 * $k . ' ' . 100 * $k . "\nprintf 'cache/Filme\\t%d\\t0\\t%d\\t0\\n' " . 700 * $k . ' ' . 700 * $k . "\n");
    chmod("$t/bin/zfs", 0755);
    file_put_contents("$t/list.txt", "$t/mnt/cache/Filme/A/a.mkv\n" . JACK_THEMES_LINE . "\n$t/mnt/cache/Filme/A/theme.mp3\n$t/mnt/cache/Filme/B/theme.mp3\n");
    $o = ['x' => 60, 'shares_dir' => "$t/shares", 'names' => ['Filme'], 'zfs' => "$t/bin/zfs", 'mnt' => "$t/mnt", 'jack_list' => "$t/list.txt", 'asleep' => [], 'ini' => "$t/ini", 'du_cache' => "$t/du.json", 'measure' => 'night'];
    $look = function (string $keep) use ($t, $o, $k): array {
        file_put_contents("$t/ini", "[GLOBAL]\nmove_when_used_above=60\n$keep");
        $l = poolLevel('cache', $o);
        $p = nightPlan($l, 100 * $k);
        return [intdiv($l['jack'], $k), intdiv($l['jack_themes'], $k), intdiv($l['others'], $k), intdiv($l['nm'], $k), intdiv($l['nm'] + $l['others'] + $l['jack'], $k), intdiv($p['jack_fetch'], $k), $p['why']];
    };
    same('his themes in the field too: his 460 KB (160 of themes) stay his, only our own 40 KB mp3 count as never moving; the parts add up to 800, his fetch',
        [[460, 160, 240, 100, 800, 40, null], [460, 160, 200, 140, 800, 0, null], [460, 160, 240, 100, 800, 40, null]], [$look(''), $look("keep_ext=mp3\nkeep_names=theme.mp3\n"), $look("keep_names=theme.mp3\n")]);
    hardeningRm($t);
}

/** A number with a zero in front, typed by hand into the ini, is that number: 08 days are eight, never none (red on 2.0.2: everything moved) */
function testMoverelliPlainNumbers(): void
{
    [$t, $run, $on] = moSizeTree(['Docs/a' => [10, 9], 'Docs/b' => [10, 7], 'Own/a' => [10, 10], 'Own/b' => [10, 8]], "min_age=08\nmover_debug=00\nmax_list=01\nmove_when_used_above=000\n[Own]\nmin_age=09");
    [$exit, $st] = $run(['--run']);
    same('plain numbers: min_age 08 and 09 - the files older than eight and nine days go, the younger stay', [0, ['Docs/a', 'Own/a'], ['Docs/b', 'Own/b'], ['8', '9']],
        [$exit, $on('disk1'), $on('cache'), array_column($st['shares'] ?? [], 'min_age')]);
    hardeningRm($t);
    // the limit: 090 is ninety - the pool at 80 % is below it, nothing goes for room; 08 in a share's own limit: eight, the oldest go
    $r = [];
    foreach (['090' => "move_when_used_above=090", '08' => "move_when_used_above=0\n[Docs]\nmove_when_used_above=08"] as $k => $ini) {
        [$t, $run, $on] = moSizeTree(['Docs/a' => [400, 1], 'Docs/b' => [400, 1]], "min_age=030\n$ini", 1000);
        [, $st] = $run(['--run']);
        $r[$k] = [count($on('cache')), $st['shares'][0]['threshold'] ?? null];
        hardeningRm($t);
    }
    same('plain numbers: the limit 090 is ninety, 08 eight', ['090' => [2, '90'], '08' => [0, '8']], $r);
    // «never» by hand, a number bash can't calculate with: very old, and the run goes on (before: 16 digits overflowed, 20 ended the run)
    foreach (['9999999999999999', '99999999999999999999', '6500000000000000'] as $big) {
        foreach (["min_age=$big", "min_age=0\n[Docs]\nmin_age=$big"] as $ini) {
            [$t, $run, $on] = moSizeTree(['Docs/a' => [10, 900]], $ini);
            [$exit] = $run(['--run']);
            same('plain numbers: ' . strtr($ini, "\n", ' ') . ' - nothing is that old, nothing moves', [0, []], [$exit, $on('disk1')]);
            hardeningRm($t);
        }
    }
    same('plain numbers: her page shows such an age as the oldest it knows, never as 0', [3650, 3650, 8, null], [moverelliIniInt('9999999999999999', 'min_age'), moverelliIniInt('4000', 'min_age'), moverelliIniInt('08', 'min_age'), moverelliIniInt('x', 'min_age')]);
    [$t, $run, $on] = moSizeTree(['Docs/a' => [10, 90], 'Docs/b' => [10, 90]], 'max_list=a[$(touch hit)]');
    $run();
    check('plain numbers: max_list is read, never calculated with unread', !file_exists("$t/cwd/hit") && count(moSizeDry($t)) === 2);
    hardeningRm($t);
}

/**
 * What stays by name is the same whatever language the run has - as the office starts it (LANG=C.UTF-8, which Unraid may not have), by hand
 * in a terminal, none at all -, and the agent counts the same files: more letters beyond a–z than spellings could be listed for, ? for one
 * character of any length, a name in an old encoding, Mac spellings, letters whose small and capital form differ in length
 */
function testMoverelliKeepLanguages(): void
{
    $stay = ['Трейлер 1.mkv', 'ТРЕЙЛЕР 2.mkv', 'мой трейлер.mkv', "Тре\u{438}\u{306}лер 3.mkv", 'Müller.txt', "Mu\u{308}ller.txt", 'M1ller.txt', 'M界ller.txt', "M\xfcller.txt", "alt\xe4.srt", 'Åland.jpg', 'åLAND.jpg', 'Хор.mp3', 'ДIYARBAKIRİ.x', 'ẞtraße.y', 'a, b.z', 'Ünïcödé ÀÈÌ.q', 'ünïCÖDÉ àèì.q'];
    $go = ['Трейле.mkv', 'Mller.txt', 'Maeller.txt', 'Aland.jpg', 'altä.sr', 'a; bb.z'];
    $files = [];
    foreach ([...$stay, ...$go] as $n) {
        $files["Docs/$n"] = [10, 90];
    }
    $r = [];
    foreach (['as the office' => ['LANG' => 'C.UTF-8'], 'a terminal' => ['LANG' => 'en_US.UTF-8', 'LC_ALL' => 'en_US.UTF-8'], 'none' => ['LANG' => '', 'LC_ALL' => 'C']] as $k => $env) {
        [$t, $run, $on] = moSizeTree($files, "min_age=30\nkeep_ext=srt\nkeep_names=*трейлер*,M?ller.txt,Åland.jpg,хор.*,ДIYARBAKIRİ.x,ẞtraße.y,a? b.z,Ünïcödé ÀÈÌ.q");
        [$exit] = $run(['--run'], $env);
        [, $out] = run(['/usr/bin/find', "$t/mnt/cache/Docs", '-type', 'f', '(', ...poolLevelKeepTests("$t/ini"), ')', '-printf', '%P\\0'], 20);
        $seen = array_values(array_filter(explode("\0", (string) $out)));
        sort($seen, SORT_STRING);
        $r[$k] = [$exit, array_map(fn ($f) => substr($f, 5), $on('cache')), $seen, str_contains((string) file_get_contents("$t/log"), 'find:')];
        $re = array_column(poolLevelKeep("$t/ini"), 're');
        hardeningRm($t);
    }
    sort($stay, SORT_STRING);
    $hex = fn (array $a): array => array_map(fn ($x) => is_array($x) ? array_map('bin2hex', $x) : $x, $a);
    foreach ($r as $k => $x) {
        same("keep languages: $k - every one that should stay stays, the rest goes, the agent counts the same", $hex([0, $stay, $stay, false]), $hex($x));
    }
    $hit = array_values(array_filter([...$stay, ...$go], fn (string $n): bool => (bool) array_filter($re, fn (string $x): bool => preg_match($x, $n) === 1)));
    sort($hit, SORT_STRING);
    same('keep languages: … and so do the lines of Jack Streamer\'s list', $hex([$stay]), $hex([$hit]));
}

/**
 * Counting what always stays holds when something goes wrong: a file gone meanwhile is no failure; a look that breaks off keeps the last value;
 * nothing known at all is said - never a silent 0 the joint run would plan with. A name with the byte 85 in it («Å», «х») ends no line, a line break in a name nothing
 */
function testMoverelliKeepLook(): void
{
    $t = hardeningTmp('mo-keep-look');
    foreach (['mnt/cache/Docs', 'shares', 'bin'] as $d) {
        @mkdir("$t/$d", 0700, true);
    }
    file_put_contents("$t/shares/Docs.cfg", "shareUseCache=\"yes\"\nshareCachePool=\"cache\"\n");
    foreach (['Åland.iso' => 100, 'хор.iso' => 50, "zwei\nZeilen.iso" => 30, 'cover.jpg' => 20, 'film.mkv' => 200] as $f => $kb) {
        file_put_contents("$t/mnt/cache/Docs/$f", random_bytes($kb * 1024));
    }
    $k = 1024;
    file_put_contents("$t/bin/zfs", "#!/bin/bash\nprintf 'cache\\t%d\\t%d\\t%d\\t0\\n' " . 700 * $k . ' ' . 300 * $k . ' ' . 300 * $k . "\nprintf 'cache/Docs\\t%d\\t0\\t%d\\t0\\n' " . 400 * $k . ' ' . 400 * $k . "\n");
    // a find that counts, then says a file went; one that breaks off
    file_put_contents("$t/bin/find-gone", "#!/bin/bash\n/usr/bin/find \"\$@\"\necho \"find: '/x/part': No such file or directory\" >&2\nexit 1\n");
    file_put_contents("$t/bin/find-bad", "#!/bin/bash\necho \"find: '/x': Input/output error\" >&2\nexit 1\n");
    foreach (glob("$t/bin/*") ?: [] as $b) {
        chmod($b, 0755);
    }
    $asked = 0;
    $o = ['x' => 60, 'shares_dir' => "$t/shares", 'names' => ['Docs'], 'zfs' => "$t/bin/zfs", 'mnt' => "$t/mnt", 'jack_list' => null, 'asleep' => [], 'ini' => "$t/ini", 'du_cache' => "$t/du.json",
          'du_launch' => function () use (&$asked): void { $asked++; }];
    $pick = fn (?array $l): array => [($l['kept'] ?? null) === null ? null : intdiv($l['kept'], $k), $l['kept_unknown'] ?? null, $l['kept_failed'] ?? null, intdiv($l['others'], $k)];
    $ini = fn (string $keep) => file_put_contents("$t/ini", "[GLOBAL]\nmove_when_used_above=60\n$keep\n");
    $ini("keep_names=*Åland*,хор*,zwei*,cover.jpg");
    same('keep look: Å and х are letters, not a line\'s end; a line break in a name counts once', [0, [200, false, false, 200]], [poolLevelDuJob('cache', $o), $pick(poolLevel('cache', $o))]);
    // a file gone while find looked: what it counted holds
    $ini('keep_ext=iso');
    same('keep look: a file gone meanwhile - what was counted holds', [0, [180, false, false, 220]], [poolLevelDuJob('cache', ['find' => "$t/bin/find-gone"] + $o), $pick(poolLevel('cache', $o))]);
    // it breaks off: the last value, said to have failed; the run's own look too
    $d = readJson("$t/du.json");
    $d['kept']['cache']['at'] = time() - 2 * POOL_KEPT_AGE;
    file_put_contents("$t/du.json", json_encode($d));
    $asked = 0;
    $bad = ['find' => "$t/bin/find-bad"] + $o;
    same('keep look: it breaks off - the last value stays', [1, [180, false, true, 220], [180, false, true, 220]], [poolLevelDuJob('cache', $bad), $pick(poolLevel('cache', $o)), $pick(poolLevel('cache', ['measure' => 'night'] + $bad))]);
    same('keep look: … and it isn\'t tried again every hour', 0, $asked);
    // nothing known: said, never 0 - and the joint run counts on none of the others going for his fetch
    $ini('keep_ext=mkv');
    poolLevelDuJob('cache', $bad);
    $l = poolLevel('cache', ['measure' => 'night'] + $bad);
    $p = nightPlan($l, 100 * $k);
    same('keep look: nothing known - said, not 0', [null, true, true, 400], $pick($l));
    same('keep look: … his fetch only what fits beside all of the others, the plan says why', [0, true, true], [$p['jack_fetch'], $p['kept_unknown'] ?? null, nightWords($p)['kept_unknown'] ?? null]);
    $p = nightPlan(array_diff_key($l, ['kept_unknown' => 1]), 100 * $k);
    same('keep look: … known (nothing always stays): as ever, and not a word of it', [100 * $k, false, false], [$p['jack_fetch'], array_key_exists('kept_unknown', $p), array_key_exists('kept_unknown', nightWords($p))]);
    hardeningRm($t);
}

/** Her settings: off writes the ini of 2.0.2 byte for byte; an older page clears nothing and is never refused; every value checked; the import */
function testMoverelliSizeSettings(): void
{
    $tmp = hardeningTmp('mo-size-set');
    $v = [];
    moverelliFixture($tmp, $v);
    $h = moverelliHost();
    $dir = "$tmp/data";
    $ini = fn (): string => (string) file_get_contents("$dir/smart_mover.ini");
    $off = ['age_by_size' => false, 'size_limit' => null, 'min_age_small' => null, 'min_age_large' => null];
    $row = ['skip' => false, 'min_age' => 14, 'move_when_used_above' => null, 'files' => [], 'patterns' => []];
    $old = moverelliTestSettings(['min_age' => 30, 'move_when_used_above' => 80, 'patterns' => ['*.nfo']], ['Filme' => $row]);
    moverelliSave($old, $h);
    $before = $ini();
    same('size settings: a page without the new keys, none saved - her ini as 2.0.2 wrote it', "# Ms. Moverelli (Unraid Secretary Office) - written by the office; change it on her setup page\n[GLOBAL]\nlog_file="
        . dataPathUser("$dir/smart_mover.log") . "\nmin_age=30\nage_stat=newest\nmove_when_used_above=80\nmove_prefer_shares=yes\nmover_debug=0\nmax_list=50\nglobal_excludes=" . dataPathUser("$dir/excludes/global.txt") . "\n\n[Filme]\nmin_age=14\n", $before);
    @unlink("$dir/smart_mover.ini");
    $new = $old;
    $new['global'] += $off + ['keep_ext' => [], 'keep_names' => []];
    $new['shares']['Filme'] += $off;
    moverelliSave($new, $h);
    same('size settings: the new page with the switch off - the same bytes', $before, $ini());

    $on = ['age_by_size' => true, 'size_limit' => 1000000000, 'min_age_small' => 30, 'min_age_large' => 'never'];
    $set = $new;
    $set['global'] = $on + ['keep_ext' => ['*.srt', '.nfo', 'srt', ''], 'keep_names' => ['cover.jpg', '*trailer*', 'a [1].x']] + $set['global'];
    $set['shares']['Docs'] = ['min_age' => null] + $row + ['age_by_size' => true, 'size_limit' => 5000, 'min_age_small' => 'never', 'min_age_large' => 0];
    moverelliSave($set, $h);
    $full = $ini();
    $s = moverelliSettings($dir);
    same('size settings: saved and read back - the one age goes along as the older of the two, «never» the oldest there is', [$on + ['keep_ext' => ['srt', 'nfo'], 'keep_names' => ['cover.jpg', '*trailer*', 'a [1].x']], 3650, 3650, ['age_by_size' => true, 'size_limit' => 5000, 'min_age_small' => 'never', 'min_age_large' => 0], $off],
        [array_intersect_key($s['global'], $on + ['keep_ext' => 1, 'keep_names' => 1]), $s['global']['min_age'], $s['shares']['Docs']['min_age'], array_intersect_key($s['shares']['Docs'], $on), array_intersect_key($s['shares']['Filme'], $on)]);
    check('size settings: … as Smart Mover reads them', str_contains($full, "\nage_by_size=yes\nsize_limit_bytes=1000000000\nmin_age_small=30\nmin_age_large=never\nkeep_ext=srt,nfo\nkeep_names=cover.jpg,*trailer*,a [1].x\n"), $full);
    $rows = array_column(moverelliShares($s, $h['shares_dir'], $h), 'by_size', 'share');
    same('size settings: what holds per share - its own, its own one age, never a prefer share', ['Back' => null, 'Docs' => ['limit' => 5000, 'small' => 'never', 'large' => 0], 'Filme' => null], array_intersect_key($rows, ['Back' => 1, 'Docs' => 1, 'Filme' => 1]));
    $back = $s;
    $back['shares']['Back'] = ['min_age' => 3650] + $s['shares']['Docs'];
    same('size settings: … a prefer share that still has two ages: no age, not the one that goes along with them', 0, array_column(moverelliShares($back, $h['shares_dir'], $h), 'min_age', 'share')['Back'] ?? null);
    moverelliSave($s, $h);
    same('size settings: … saved again unchanged - the same bytes', $full, $ini());

    // an older page, still open: it sends its own keys only, and leaves out Docs, whose one rule it doesn't know
    moverelliSave($old, $h);
    same('size settings: an older page saves - nothing cleared', $full, $ini());
    $changed = $old;
    $changed['global']['move_when_used_above'] = 85;
    moverelliSave($changed, $h);
    same('size settings: … its change taken, the rest kept', str_replace("\nmove_when_used_above=80\n", "\nmove_when_used_above=85\n", $full), $ini());
    // back on 2.0.2 the ini's one age counts for every file: as Smart Mover reads it without the new keys, nothing the two ages keep would go
    $two = $new;
    $two['global'] = ['age_by_size' => true, 'size_limit' => 5000, 'min_age_small' => 9, 'min_age_large' => 40] + $two['global'];
    $two['shares']['Docs'] = ['min_age' => null, 'age_by_size' => true, 'size_limit' => 5000, 'min_age_small' => 'never', 'min_age_large' => 0] + $row;
    moverelliSave($two, $h);
    $r = moverelliIniRead("$dir/smart_mover.ini");
    same('size settings: … an office from before reads the older age, for all and for the share', ['40', '3650', '14'], [$r['GLOBAL']['min_age'] ?? null, $r['Docs']['min_age'] ?? null, $r['Filme']['min_age'] ?? null]);
    moverelliSave($set, $h);
    $gone = $s;
    unset($gone['shares']['Docs']);
    $gone['global'] = ['min_age' => 30] + $off + ['keep_ext' => [], 'keep_names' => []] + $gone['global'];
    moverelliSave($gone, $h);
    same('size settings: the new page takes them out - the ini of 2.0.2 again', $before, $ini());

    $bad = function (array $g, array $sh = []) use ($old, $on, $row, $h): string {
        try {
            $in = $old;
            $in['global'] = $g + $in['global'];
            if ($sh) {
                $in['shares']['Filme'] = $sh + $row;
            }
            moverelliSave($in, $h);
            return 'ok';
        } catch (Problem $p) {
            return $p->key . ':' . ($p->params['field'] ?? '');
        }
    };
    $b = 'moverelli_bad_value:';
    same('size settings: refused - each named', ["{$b}age_by_size", "{$b}size_limit", "{$b}size_limit", "{$b}size_limit", "{$b}min_age_small", "{$b}min_age_large", "{$b}min_age_large", "{$b}Filme.size_limit",
        "{$b}keep_ext", "{$b}keep_ext", "{$b}keep_names", "{$b}keep_names", "{$b}keep_names", "{$b}keep_names"],
        [$bad(['age_by_size' => 'yes']), $bad(['size_limit' => null] + $on), $bad(['size_limit' => 999] + $on), $bad(['size_limit' => '5000'] + $on), $bad(['min_age_small' => null] + $on), $bad(['min_age_large' => 'nie'] + $on),
         $bad(['min_age_large' => 3651] + $on), $bad([], ['size_limit' => 1.5] + $on), $bad(['keep_ext' => 'srt']), $bad(['keep_ext' => ['*']]), $bad(['keep_names' => ['a/b']]), $bad(['keep_names' => ["a\nb"]]), $bad(['keep_names' => ['a,b']]), $bad(['keep_names' => ['*']])]);
    same('size settings: … nothing written', $before, $ini());

    // the import: another office's ini - taken whole, or blocked, never half
    $fs = "$tmp/fs";
    $from = '/mnt/user/system/old';
    @mkdir("$fs$from", 0700, true);
    file_put_contents("$tmp/shares/system.cfg", "shareUseCache=\"only\"\nshareCachePool=\"cache\"\n");
    $GLOBALS['moverelliHost']['import'] = ['fs' => $fs, 'pools' => ['/mnt/cache'], 'asleep' => ['cache' => false], 'own_below' => [$dir], 'jack_dirs' => []];
    $ctx = moverelliImportContext(moverelliHost());
    $plan = function (string $text) use ($fs, $from, $ctx): array {
        file_put_contents("$fs$from/smart_mover.ini", "[GLOBAL]\nmin_age=5\n$text");
        return moverelliImportPlan($from, $ctx);
    };
    try {
        $p = $plan("age_by_size=yes\nsize_limit_bytes=5000\nmin_age_small=9\nmin_age_large=never\nkeep_ext=srt\n[Docs]\nage_by_size=yes\nsize_limit_bytes=7000\nmin_age_small=1\nmin_age_large=2\n");
        same('size import: taken over, for all and for a share', [true, [], 5000, 'never', ['srt'], 7000], [$p['preview']['ready'], $p['preview']['left'], $p['set']['global']['size_limit'], $p['set']['global']['min_age_large'],
            $p['set']['global']['keep_ext'], $p['set']['shares']['Docs']['size_limit'] ?? null]);
        $p = $plan("age_by_size=yes\nsize_limit_bytes=5G\nmin_age_small=9\n");
        same('size import: a value that is none blocks it', [false, ['size_limit_bytes', 'min_age_large']], [$p['preview']['ready'], array_column($p['preview']['blocked'], 'key')]);
        $p = $plan('');
        same('size import: an ini without them - off, whatever hers says now', [true, false, []], [$p['preview']['ready'], $p['set']['global']['age_by_size'], $p['set']['global']['keep_ext']]);
    } catch (Problem $e) {
        check('size import: it plans', false, $e->key . ' ' . json_encode($e->params));
    }
    // the reason on its way to the pages: known shapes only
    $f = ['name' => 'Docs/a', 'bytes' => 5, 'from' => 'cache', 'to' => 'array'];
    same('why: the picture\'s files carry it, an older status has none, anything else is dropped', ['large:7', 'room', null, null, null],
        array_map(fn ($x) => $x['why'] ?? null, nightFiles([$f + ['why' => 'large:7'], $f + ['why' => 'room'], $f, $f + ['why' => '<b>'], $f + ['why' => ['x']]], 'her')));
    unset($GLOBALS['moverelliHost']);
    hardeningRm($tmp);
}

/** What always stays counts as never moving: her «never below X» sees it, measured in the background and in a run; without an entry nothing is looked for */
function testMoverelliKeepLevel(): void
{
    $t = hardeningTmp('mo-keep-level');
    foreach (['mnt/cache/Docs', 'mnt/cache/Filme', 'shares', 'bin'] as $d) {
        @mkdir("$t/$d", 0700, true);
    }
    foreach (['Docs', 'Filme'] as $s) {
        file_put_contents("$t/shares/$s.cfg", "shareUseCache=\"yes\"\nshareCachePool=\"cache\"\n");
    }
    foreach (['Docs/a.iso' => 400, 'Docs/b.bin' => 100, 'Filme/c.iso' => 200, 'Filme/his.iso' => 100] as $f => $kb) {
        file_put_contents("$t/mnt/cache/$f", random_bytes($kb * 1024));
    }
    $k = 1024;
    // 1000 KB: 100 never move, Docs 500, Filme 300, 100 free
    file_put_contents("$t/bin/zfs", "#!/bin/bash\nprintf 'cache\\t%d\\t%d\\t%d\\t0\\n' " . 900 * $k . ' ' . 100 * $k . ' ' . 100 * $k . "\nprintf 'cache/Docs\\t%d\\t0\\t%d\\t0\\n' " . 500 * $k . ' ' . 500 * $k
        . "\nprintf 'cache/Filme\\t%d\\t0\\t%d\\t0\\n' " . 300 * $k . ' ' . 300 * $k . "\n");
    chmod("$t/bin/zfs", 0755);
    file_put_contents("$t/his.txt", "$t/mnt/cache/Filme/his.iso\n");
    $asked = [];
    $o = ['x' => 50, 'shares_dir' => "$t/shares", 'names' => ['Docs', 'Filme'], 'zfs' => "$t/bin/zfs", 'mnt' => "$t/mnt", 'jack_list' => "$t/his.txt", 'asleep' => [], 'ini' => "$t/ini",
          'du_cache' => "$t/du.json", 'du_launch' => function (string $p) use (&$asked): void { $asked[] = $p; }];
    $pick = fn (?array $l): array => [intdiv($l['nm'], $k), intdiv($l['others'], $k), $l['never'], isset($l['kept']) ? intdiv($l['kept'], $k) : null, $l['kept_unknown'] ?? null];
    file_put_contents("$t/ini", "[GLOBAL]\nmove_when_used_above=50\n");
    same('keep level: no entry - the numbers of before, nothing looked for', [[100, 700, false, null, null], [], false], [$pick(poolLevel('cache', $o)), $asked, is_file("$t/du.json")]);
    file_put_contents("$t/ini", "[GLOBAL]\nmove_when_used_above=50\nkeep_ext=iso\n");
    $first = [$pick(poolLevel('cache', $o)), $pick(poolLevel('cache', $o))];
    same('keep level: not measured yet - said, asked for once', [[[100, 700, false, null, true], [100, 700, false, null, true]], ['cache']], [$first, $asked]);
    same('keep level: the background job measures it (a ZFS pool too)', 0, poolLevelDuJob('cache', $o));
    $l = poolLevel('cache', $o);
    same('keep level: 600 KB of images always stay (his own film is not counted twice) - with them she never gets below X', [700, 100, true, 600, false], $pick($l));
    $p = nightPlan($l);
    same('keep level: … the joint run plans with what really goes, and says why', ['never', 100 * $k], [$p['why'], $p['others_back']]);
    file_put_contents("$t/ini", "[GLOBAL]\nmove_when_used_above=50\nkeep_ext=bin\n");
    same('keep level: other entries - the old number is not theirs, asked for at once', [[100, 700, false, null, true], ['cache', 'cache']], [$pick(poolLevel('cache', $o)), $asked]);
    same('keep level: a run measures it itself', [200, 600, false, 100, false], $pick(poolLevel('cache', ['measure' => 'night'] + $o)));
    hardeningRm($t);
}

/** Her page: the switch takes the age over for both, the limit in decimal units, «never», the reasons in words, the changes named, what blocks «Save» */
function testMoverelliSizePage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('size page: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('mo-size-page');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const mk = (tag, cls, text) => { const n = { tag, cls, textContent: text == null ? '' : String(text), children: [], dataset: {}, style: {}, classList: { toggle() {} }, disabled: false,
  append(...c) { this.children.push(...c); }, appendChild(c) { this.children.push(c); return c; }, setAttribute() {}, addEventListener() {},
  all() { return this.children.flatMap((c) => (c && c.all ? [c, ...c.all()] : [])); }, querySelector(q) { return this.all().find((c) => c.tag === q) || null; } };
  Object.defineProperty(n, 'innerHTML', { set() { n.children = []; } }); return n; };
globalThis.Option = function (text, value) { return Object.assign(mk('option', '', text), { value }); };
globalThis.document = { createTextNode: (t) => t };
globalThis.Office = { scope: () => T, t: T, el: mk, fmt: { size: (b) => b + ' B', number: (n) => String(n) }, desk: () => {}, places: () => {}, placesFrom: () => {}, store: () => null,
  agent: { running: true }, place: (k, n) => n, go: () => {}, sectionHead: () => mk('h') };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const m = OFFICE_DESK_TESTS.moverelli;
const out = {};
out.split = [1e9, 1.5e9, 2e12, 1000, 1234567, 999e9].map((b) => m.limitWords(b));
out.why = ['large:7', 'small:30', 'age:30', 'room', 'large:0', '', undefined, 'x:1', 'large:7x'].map((c) => m.whyText(c));
out.keep = [m.keepOf(' srt, *.NFO ,.srt,, ', true), m.keepOf('cover.jpg, *trailer*\na b', false), m.keepOf('*', true)];
out.way = [m.onWayText({ name: 'a/x.mkv', from: 'cache', to: 'array', why: 'large:7' }), m.onWayText({ name: 'x.mkv', from: 'cache', to: 'array' })];
const off = { age_by_size: false, size_limit: null, min_age_small: null, min_age_large: null };
const set = (g) => ({ global: { min_age: 30, move_when_used_above: 80, move_prefer_shares: true, mover_debug: 0, max_list: 50, files: [], patterns: [], ...g }, shares: {} });
const shares = [{ share: 'Filme', state: 'moves', mode: 'yes', from: 'cache', to: 'array', min_age: 30, threshold: 80 }];
const st = (g, x) => ({ configured: true, mover: { off: true }, jack: { hired: false }, shares: shares.map((s) => ({ ...s, ...x })), settings: set(g), levels: {} });
const find = (n, key) => n.all().find((c) => c.tag === 'label' && c.children.some((x) => x.textContent === key));
const tick = (n, key, on) => { const l = find(n, key); l.children[0].checked = on; l.children[0].onchange(); };
// an agent that doesn't know the keys: nothing offered
m.setState(st({}));
m.initForm();
out.oldAgent = !!find(m.ageFields('', m.getForm().global, '', true), 'setup.by_size');
m.setState(st({ ...off, keep_ext: [], keep_names: [] }));
m.initForm();
const g = m.getForm().global;
const box = m.ageFields('', g, '', true);
out.same0 = m.setupChangeRows(m.formSettings(m.getForm()), m.formSettings(m.getForm())).length;
const was = m.formSettings(m.getForm());
tick(box, 'setup.by_size', true);
out.on = [g.age_by_size, g.size_limit, g.min_age_small, g.min_age_large, m.formTurn()];
const nevers = box.all().filter((c) => c.tag === 'label' && c.children.some((x) => x.textContent === 'setup.never'));
nevers[1].children[0].checked = true; nevers[1].children[0].onchange();
out.never = [g.min_age_large, m.formTurn()];
out.rows = m.setupChangeRows(was, m.formSettings(m.getForm())).map((r) => [r.label, r.what]);
nevers[1].children[0].checked = false; nevers[1].children[0].onchange();
out.back = g.min_age_large;
g.size_limit = null; g.min_age_small = 1.5; g.keep_names = ['a/b'];
out.problems = m.setupProblems(m.getForm()).map((p) => [p.at, p.text]);
g.keep_names = [];
tick(box, 'setup.by_size', false);
out.off = [g.age_by_size, g.size_limit, g.min_age, m.setupChangeRows(was, m.formSettings(m.getForm())).length];
// a share takes over the rule for all
Object.assign(g, { age_by_size: true, size_limit: 5e6, min_age_small: 30, min_age_large: 7 });
const sv = m.getForm().shares.Filme;
const texts = (n) => n.all().map((c) => c.textContent).filter(Boolean);
const now = (n) => n.all().filter((c) => c.cls === 'mo-now').map((c) => c.textContent);
const sb = m.ageFields('Filme', sv, '', true);
out.now = [now(sb)[0]];
sv.min_age = 90;
out.now.push(m.nowWords(sv), now(m.ageFields('Filme', sv, '', true))[0]);
sv.min_age = null;
tick(sb, 'setup.by_size_own', true);
out.now.push(now(sb)[0]);
out.nowNone = [now(m.ageFields('', g, '', true)).length, now(m.ageFields('Filme', sv, '', false)).length];
tick(sb, 'setup.by_size_own', false);
out.shareBack = [sv.age_by_size, sv.min_age];           // on and off again without a change: as it was, no age of its own left behind
tick(sb, 'setup.by_size_own', true);
sv.min_age_small = 'never';
tick(sb, 'setup.by_size_own', false);
out.shareOlder = sv.min_age;                            // changed meanwhile: the older of the two stands there
sv.min_age = null;
tick(sb, 'setup.by_size_own', true);
out.share = [sv.size_limit, sv.min_age_small, sv.min_age_large, Object.keys(m.formSettings(m.getForm()).shares)];
out.prefer = !!find(m.ageFields('Filme', sv, '', false), 'setup.by_size');
// a prefer share with two ages from before: an empty field; an age typed takes their place
const pv = { ...sv, age_by_size: true, size_limit: 5e6, min_age_small: 'never', min_age_large: 7, min_age: 3650 };
const pf = m.ageFields('Filme', pv, '', false).all().find((c) => c.tag === 'input');
out.preferOld = [pf.value, pv.age_by_size];
pf.value = '4'; pf.oninput();
out.preferOld.push(pv.age_by_size, pv.min_age);
// the words of the rules
const by = { limit: 1e9, small: 30, large: 7 };
m.setState(st({}, { by_size: by }));
out.lines = [m.shareRuleLines(st({}, { by_size: by })), m.shareRuleLines(st({})), m.byTurn(st({}, { by_size: { ...by, large: 30 } })), m.byTurn(st({}, { by_size: by, threshold: 0 })), m.ageRule()];
const c = { size: 1000, used: 900, movable: 100, kept: 600, kept_unknown: false, kept_failed: false };
out.level = m.levelLines('cache', c, { move_when_used_above: 50 });
out.unknown = [[false, 0], [true, 0]].map(([f]) => m.levelLines('cache', { size: 1000, used: 900, movable: 800, kept: null, kept_unknown: true, kept_failed: f }, { move_when_used_above: 50 }).lines.filter((x) => x.includes('kept')));
out.tonight = [m.tonightText({ measured: true, goes: 5, kept_unknown: true }, false), m.tonightText({ measured: true, goes: 5 }, false)];
console.log(JSON.stringify(out));
JS);
    $o = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/moverelli/desk.js') . ' 2>&1'), true);
    check('size page: it runs', is_array($o), (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/moverelli/desk.js') . ' 2>&1 | head -20'));
    $o = is_array($o) ? $o : [];
    same('size page: the limit in decimal units', ['1 GB', '1.5 GB', '2 TB', '1 KB', '1234.567 KB', '999 GB'], $o['split'] ?? null);
    same('size page: why, in words - nothing for what it doesn\'t know', ['why.large {"n":7}', 'why.small {"n":30}', 'why.age {"n":30}', 'why.room', 'why.large_now', '', '', '', ''], $o['why'] ?? null);
    same('size page: what is typed for what stays - a dot or star in front is no matter, a lone star stays to be refused', [['srt', 'NFO'], ['cover.jpg', '*trailer*', 'a b'], ['*']], $o['keep'] ?? null);
    same('size page: the file on its way with its reason, without one as before', [true, false], [str_ends_with($o['way'][0] ?? '', ' · why.large {"n":7}'), str_contains($o['way'][1] ?? '', 'why')]);
    same('size page: an agent that doesn\'t know it - not offered', false, $o['oldAgent'] ?? null);
    same('size page: switched on - both take over the age, the order stays the oldest first', [0, [true, 1000000000, 30, 30, false]], [$o['same0'] ?? null, $o['on'] ?? null]);
    same('size page: «never», and the number back when it is taken off', [['never', true], 30], [$o['never'] ?? null, $o['back'] ?? null]);
    same('size page: … one change, old and new in words', [['setup.row_global {"what":"setup.by_size"}', 'setup.fill_off → size.rule {"limit":"1 GB","small":"size.after {\"n\":30}","large":"setup.never"}']], $o['rows'] ?? null);
    same('size page: what blocks «Save»', [['size', 'setup.err_size'], ['size', 'setup.err_days'], ['keep', 'setup.err_keep {"value":"a/b"}']], $o['problems'] ?? null);
    same('size page: switched off - as if never on', [false, null, 30, 0], $o['off'] ?? null);
    same('size page: a share takes over the rule for all; a prefer share isn\'t offered it', [[5000000, 30, 7, ['Filme']], false], [$o['share'] ?? null, $o['prefer'] ?? null]);
    $all = 'size.rule {"limit":"5 MB","small":"size.after {\"n\":30}","large":"size.after {\"n\":7}"}';
    $q = fn (string $x): string => substr((string) json_encode($x), 1, -1);
    same('size page: a share always says what holds for it - as for all, an age of its own whatever the size, a rule of its own', [
        'setup.now_as_all {"rule":"' . $q($all) . '"}', 'setup.now_own_age {"rule":"' . $q('size.all {"after":"' . $q('size.after {"n":90}') . '"}') . '"}',
        'setup.now_own_age {"rule":"' . $q('size.all {"after":"' . $q('size.after {"n":90}') . '"}') . '"}', 'setup.now_own_rule {"rule":"' . $q($all) . '"}'], $o['now'] ?? null);
    same('size page: a prefer share with two ages from before - no age shown, one typed is its own', ['', true, false, 4], $o['preferOld'] ?? null);
    same('size page: … not over the rule for all, nor for a prefer share', [0, 0], $o['nowNone'] ?? null);
    same('size page: the share\'s own rule on and off again - no age left behind; changed meanwhile - the older of the two', [[false, null], 3650], [$o['shareBack'] ?? null, $o['shareOlder'] ?? null]);
    same('size page: what always stays not measured yet, not measurable - each said; and in the next run\'s line', [[['setup.level_kept_wait'], ['setup.level_kept_unknown']], [true, false]],
        [$o['unknown'] ?? null, array_map(fn ($x) => str_contains((string) $x, 'night.kept_unknown'), $o['tonight'] ?? [])]);
    same('size page: the rules in words, whose turn comes first only with two ages and a limit', [
        ['size.rule {"limit":"1 GB","small":"size.after {\"n\":30}","large":"size.after {\"n\":7}"} · rule_fill_turn {"pct":80}'], ['rule_age {"n":30} · rule_fill {"pct":80}'], false, false, ['mixed' => true]], $o['lines'] ?? null);
    same('size page: the pool says how much always stays, and that she never gets below X', [true, true], [in_array('setup.level_kept {"size":"600 B"}', $o['level']['lines'] ?? [], true), str_starts_with($o['level']['warn'] ?? '', 'setup.level_never')]);
    hardeningRm($tmp);
}
