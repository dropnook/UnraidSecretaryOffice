<?php
declare(strict_types=1);

/*
 * A whole share back into an empty share, as one copy (konzept-usb-files.md §7.2, piece F3) — functions only, loaded by
 * restore.php:
 *   - the plan (rsPlanFill()): one copy step of the share's top folder in that moment, however many entries lie there;
 *     nothing goes aside, because nothing is there
 *   - the copy (rsDoFill()) keeps in its journal what a later restore needs to go on with it (`begun`): since when it
 *     copied, up to when what it wrote is surely on the disks, and on which boot
 *   - «Continue copying…» (rsPlanContinue()): a restore of its own, linked with the one that broke off. What is there
 *     stays, what someone changed since stays too, half files and anything a power cut may have emptied are copied again
 *   - nothing anyone saves in the share meanwhile is written over or left out without its name: rsync never touches a name
 *     that is there, what it replaced in the same moment it was saved comes back (rsFillBack()), and after the copy both
 *     sides are looked at once more (rsFillTheirs())
 *   - rsync's exit 23 from a backup target (`target` in a copy step, set by whoever plans a copy from one): the copy
 *     ended, and the files it could not read are named (rsMissed()); never from anything else
 */

const RS_FILL_SYNC   = 120.0;       // s: how often a fill has what it wrote brought onto the disks (its checkpoint)
const RS_MISSED_SHOW = 50;          // names kept in the journal for the page; all of them in the restore's folder
const RS_MISSED_MAX  = 4000;        // more than that isn't «a few files missing»
const RS_NAME_LISTS  = ['missed', 'unsure', 'kept', 'kept_dirs'];       // what a copy's end names (rsNamesResult())

// --------------------------------------------------------------------- rsync read by name

/** A name as rsync says it (\#ooo for a control character, a backslash before such a thing, high bytes under LC_ALL=C) */
function rsUnescape(string $name): string
{
    return (string) preg_replace_callback('/\\\\#([0-7]{3})/', fn ($m) => chr(octdec($m[1]) & 255), $name);
}

/** A name as an anchored pattern of rsync's: a wildcard in it stands for itself (a backslash only counts beside one) */
function rsPattern(string $name): string
{
    return '/' . (strpbrk($name, '*?[') === false ? $name : preg_replace('/[\\\\*?\[]/', '\\\\$0', $name));
}

/**
 * What rsync (3.5) said in $log from byte $from on, after exit 23: the files and folders it could not READ, as paths below
 * the sources $roots. The same lines the engine reads in files.sh (files_errs()). Null as soon as one line is anything
 * else — an error where it writes, a source that isn't there any more, a word nobody knows: then nobody knows what is missing.
 *
 * @param list<string> $roots
 * @return array{files: array<string, true>, dirs: array<string, true>}|null
 */
function rsMissedRead(string $log, int $from, array $roots, ?string &$odd = null): ?array
{
    $odd = null;
    $h = @fopen($log, 'r');
    if ($h === false) {
        $odd = 'no log';
        return null;
    }
    fseek($h, $from);
    $files = $dirs = [];
    while (($l = fgets($h)) !== false) {
        $l = rtrim($l, "\n");
        if ($l === '' || preg_match('/^(rsync (error|warning): |IO error encountered -- skipping file deletion$|WARNING: .* failed verification -- update .* \(will try again\)\.$)/s', $l)) {
            continue;
        }
        $dir = false;
        $rel = null;
        if (preg_match('/^ERROR: (.*) failed verification -- update .*\.$/s', $l, $m)) {
            $rel = rsUnescape($m[1]);
        } elseif (preg_match('/^rsync: \[sender\] (?:read errors mapping|send_files failed to open) "(.*)": [A-Z]/s', $l, $m)
            || preg_match('/^rsync: \[sender\] readlink_stat\("(.*)"\) failed: [A-Z]/s', $l, $m)
            || ($dir = preg_match('/^rsync: \[sender\] (?:readdir\("(.*)"\): |opendir "(.*)" failed: )[A-Z]/s', $l, $m, PREG_UNMATCHED_AS_NULL) === 1)) {
            $path = rsUnescape((string) ($m[1] ?? $m[2] ?? ''));
            foreach ($roots as $root) {
                $rel ??= str_starts_with($path, "$root/") ? substr($path, strlen($root) + 1) : null;
            }
        }
        if ($rel === null || trim($rel, './') === '' || str_contains("/$rel/", '/../') || count($files) + count($dirs) > RS_MISSED_MAX) {
            $odd = $l;
            fclose($h);
            return null;
        }
        $dir ? $dirs[rtrim($rel, '/')] = true : $files[$rel] = true;
    }
    fclose($h);
    // what lies in a folder that could not be listed belongs to that folder
    $dirs = array_filter($dirs, fn ($x) => !rsBelowAny(dirname((string) $x), $dirs), ARRAY_FILTER_USE_KEY);
    $files = array_filter($files, fn ($x) => !rsBelowAny((string) $x, $dirs), ARRAY_FILTER_USE_KEY);
    return ['files' => $files, 'dirs' => $dirs];
}

/** Is $rel one of these folders, or inside one? */
function rsBelowAny(string $rel, array $dirs): bool
{
    for ($d = $rel; $d !== '.' && $d !== '/' && $d !== ''; $d = dirname($d)) {
        if (isset($dirs[$d])) {
            return true;
        }
    }
    return false;
}

/** A command whose output goes into $out (a file of the restore's own folder), its errors into the log; the heartbeat goes on */
function rsIntoFile(array &$j, array $cmd, string $out): int
{
    @unlink($out);
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', rsDir($j['id']) . '/log.txt', 'a']], $pipes, '/', rsEnv());
    return is_resource($p) ? rsWait($j, [$p])[0] : -1;
}

/**
 * The same copy once more without copying: what it would still do, as [rsync's 11 letters, the path below the source] —
 * lines that name only an attribute (a «.» first) left out; for another name of a file also which one it belongs to (no path
 * holds «//»; both there, but two files: the letters after «hf» are blanks). $exit: rsync's; $said: where its errors begin in the log.
 *
 * @param-out int $exit
 * @param-out int $said
 * @return Generator<int, array{0: string, 1: string, 2: string}>
 */
function rsLook(array &$j, array $opts, array $args, ?int &$exit, ?int &$said): Generator
{
    $log = rsDir($j['id']) . '/log.txt';
    $out = rsDir($j['id']) . '/look.txt';
    clearstatcache(true, $log);
    $said = (int) @filesize($log);
    $exit = rsIntoFile($j, array_merge(['rsync', '-n', '-aHX', '--sparse', '--numeric-ids', '--no-inc-recursive', '--out-format=%i %n//%L'], $opts, $args), $out);
    return (function () use (&$j, $out): Generator {
        $h = @fopen($out, 'r');
        for ($n = 1; $h && ($l = fgets($h)) !== false; $n++) {
            if ($n % 500 === 0) {
                rsBeat($j);                 // a long list looked at on slow disks: the heartbeat goes on
            }
            if (preg_match('~^([<>ch][fdLDS](?:[^ ]{9}| {9})) (.+?)//(.*)$~sD', rtrim($l, "\n"), $m)) {
                yield [$m[1], rtrim(rsUnescape($m[2]), '/'), str_starts_with($m[3], ' => ') ? rsUnescape(substr($m[3], 4)) : ''];
            } elseif (preg_match('/^cannot delete non-empty directory: (.+)$/sD', rtrim($l, "\n"), $m)) {
                yield ['*folder', rsUnescape($m[1]), ''];                  // a folder with something in it where a file should go: not itemized
            }
        }
        if ($h) {
            fclose($h);
        }
        @unlink($out);
    })();
}

/** The first source that has $rel (as rsync takes it), or null */
function rsFromWhich(array $sources, string $rel): ?string
{
    foreach ($sources as $s) {
        if (@lstat("$s/$rel") !== false) {
            return "$s/$rel";
        }
    }
    return null;
}

/**
 * After exit 23 from a backup target: the files that are missing, by name — or null when that can't be said for sure (then
 * the copy failed, as from anywhere else). Every error rsync named must be one of reading; the source must still be there
 * and its disk answer (one pulled out or gone offline reads like one bad file after the other: rsfAnswers()); a half file is
 * taken away (never in a fill, where a file of that name is someone's); and the same copy as a dry run must find nothing else
 * left to do, but another name (a hard link) of a file that is missing.
 *
 * @param list<string> $sources  as rsync got them, without the slash at the end
 * @return list<string>|null  paths below the sources, a folder with a slash at its end
 */
function rsMissed(array &$j, int $i, array $opts, array $sources, string $to, int $said): ?array
{
    $log = rsDir($j['id']) . '/log.txt';
    $no = function (string $why) use ($j): null {
        rsLog($j['id'], "  what is missing can't be said for sure: $why");
        return null;
    };
    $r = rsMissedRead($log, $said, $sources, $odd);
    if ($r === null || (!$r['files'] && !$r['dirs'])) {
        return $no($odd ?? 'rsync names nothing');
    }
    if (!rsfAnswers($sources)) {
        return $no('the USB disk does not answer any more');
    }
    clearstatcache();
    foreach ($sources as $s) {
        if (!is_dir($s) || @scandir($s) === false) {
            return $no("$s is gone");
        }
    }
    $inodes = [];
    foreach (array_keys($r['files']) as $rel) {
        $src = rsFromWhich($sources, (string) $rel);
        $st = $src !== null ? @lstat($src) : false;
        if ($st && $st['nlink'] > 1) {
            $inodes["{$st['dev']}:{$st['ino']}"] = true;
        }
        $is = @lstat("$to/$rel");
        if ($is && !in_array('--ignore-existing', $opts, true) && ($is['mode'] & 0170000) === 0100000 && (!$st || $is['size'] !== $st['size'] || $is['mtime'] !== $st['mtime'])) {
            @unlink("$to/$rel");
        }
    }
    $left = rsLook($j, $opts, array_merge(array_map(fn ($s) => "$s/", $sources), ["$to/"]), $exit, $at);
    $again = $exit === 0 || $exit === 23 ? rsMissedRead($log, (int) $at, $sources, $odd) : null;
    if ($again === null) {
        return $no($odd ?? "the second look ended with $exit");
    }
    foreach (array_keys($again['dirs']) as $d) {
        if (!rsBelowAny((string) $d, $r['dirs'])) {
            return $no("another folder than before can't be listed: " . rsNameShown((string) $d));
        }
    }
    foreach ($left as [$what, $rel]) {
        if (trim(substr($what, 2)) === '' || isset($r['files'][$rel]) || rsBelowAny($rel, $r['dirs'])) {
            continue;
        }
        $src = rsFromWhich($sources, $rel);
        $st = $src !== null ? @lstat($src) : false;
        if (!$st || !isset($inodes["{$st['dev']}:{$st['ino']}"])) {
            return $no('something else is missing too: ' . rsNameShown($rel));
        }
        $r['files'][$rel] = true;
    }
    $out = array_map('strval', array_merge(array_keys($r['files']), array_map(fn ($d) => "$d/", array_keys($r['dirs']))));
    sort($out, SORT_STRING);
    return $out;
}

/** The end of a copy with files missing: a warning that names them */
function rsMissedResult(array &$j, int $i, array $missed): array
{
    return rsNamesResult($j, $i, 'missed', $missed, "not copied, it can't be read");
}

/**
 * A warning that names files: the first ones in the sentence and in the journal (steps[i].<key>), all of them in the
 * restore's folder (<key>-<step>, for the page: rsStepNames()) and each with a line in the log.
 */
function rsNamesResult(array &$j, int $i, string $key, array $names, string $log): array
{
    writeAtomic(rsDir($j['id']) . "/$key-$i", implode("\0", $names), 0600, 0, 0);
    $show = rsNamesShown($names);
    foreach ($show as $n) {
        rsLog($j['id'], "  $log: $n");
    }
    $j['steps'][$i][$key] = array_slice($show, 0, RS_MISSED_SHOW);
    return ['state' => 'warning', 'note' => "copy_$key", 'params' => ['n' => count($names), 'names' => rsNamesSome($show)]];
}

/** The names a journal holds only the first ones of, for its entry on the page: step => list => names (the first RS_MISSED_MAX) */
function rsStepNames(array $j): array
{
    $out = [];
    foreach ((array) ($j['steps'] ?? []) as $i => $s) {
        foreach (RS_NAME_LISTS as $key) {
            if (is_array($s) && count((array) ($s[$key] ?? [])) >= RS_MISSED_SHOW) {
                $all = explode("\0", (string) @file_get_contents(rsDir((string) $j['id']) . "/$key-$i", false, null, 0, 1 << 24), RS_MISSED_MAX + 1);
                $out[$i][$key] = rsNamesShown(array_slice(array_filter($all, fn ($n) => $n !== ''), 0, RS_MISSED_MAX));
            }
        }
    }
    return $out;
}

/** @return list<string> */
function rsNamesShown(array $names): array
{
    return array_values(array_map(fn ($n) => mb_scrub(rsNameShown((string) $n)), $names));
}

/** A few names for a sentence, and how many more */
function rsNamesSome(array $names): string
{
    return implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' + ' . (count($names) - 5) : '');
}

/**
 * A disk of the VM in $xml that a copy of this restore could not read (rsMissedResult()), or null: the folder it was copied
 * to, or the place it was moved to after that.
 */
function rsMissedDisk(array $j, string $xml): ?string
{
    $lost = [];
    foreach ((array) $j['steps'] as $i => $s) {
        if (($s['do'] ?? '') !== 'copy' || empty($s['missed'])) {
            continue;
        }
        $at = (string) ($s['to'] ?? '');
        foreach ((array) $j['steps'] as $m) {
            $at = ($m['do'] ?? '') === 'move' && ($m['from'] ?? null) === $at ? (string) $m['to'] : $at;
        }
        foreach (explode("\0", (string) @file_get_contents(rsDir($j['id']) . "/missed-$i")) as $rel) {
            $lost[rsShareKey("$at/$rel") ?? rtrim("$at/$rel", '/')] = true;
        }
    }
    $dom = $lost ? @simplexml_load_string((string) @file_get_contents($xml, false, null, 0, 1 << 22), 'SimpleXMLElement', LIBXML_NONET) : false;
    foreach ($dom ? $dom->xpath('/domain/devices/disk[not(@device="cdrom") and not(@device="floppy")]/source') ?: [] : [] as $src) {
        $disk = (string) ($src['file'] ?? $src['dev'] ?? '');
        if ($disk !== '' && rsBelowAny(rsShareKey($disk) ?? $disk, $lost)) {
            return $disk;
        }
    }
    return null;
}

// --------------------------------------------------------------------- the plan

/**
 * «A whole share into an empty share»: one copy of its top folder in that moment ($e: rsMomentEntries()), straight into the
 * share. What uses the share stops until the copy is done — it must not write into half a share. Up to RS_ENTRIES_MAX
 * entries «Put back» takes them out again one by one, as ever; beyond that there is none.
 */
function rsPlanFill(array $plan, array $moment, array $places, array $e, array $owner, array &$ctx): array
{
    $share = (string) $plan['options']['share'];
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $to = "$user/$share";
    $names = array_map('strval', array_keys($e['names']));
    $all = $e['count'] <= RS_ENTRIES_MAX;
    $plan['target']['mode'] = $plan['method'] = 'swap';
    $plan['target']['items'] = $all ? $names : null;
    $plan['options']['nothing_live'] = $plan['options']['fill'] = $plan['fill'] = true;
    $plan['notes'] = array_values(array_filter($plan['notes'], fn ($n) => $n['key'] !== 'note.files_names_left'));       // copied with the rest
    $plan['notes'][] = ['key' => 'note.files_share_empty', 'params' => ['share' => $share]];
    $plan['notes'][] = ['key' => 'note.fill', 'params' => ['n' => $e['count'] + count($e['left'])]];

    $from = $tops = $snaps = [];
    foreach ($moment['holds'] as $b) {
        $p = $moment['parts'][$b];
        $from[] = rtrim((string) $p['path'], '/');
        $tops[] = $p['top'] ?? null;
        $snaps[] = str_contains((string) $p['path'], '/.zfs/snapshot/') && str_contains((string) $p['snap'], '@') ? (string) $p['snap'] : null;
    }
    // datasets deeper in it, empty in this state (the code review, 3): those at its top are entries, named already
    $in = ['sure' => [], 'maybe' => [], 'here' => []];
    foreach ($moment['holds'] as $b) {
        $in = array_merge_recursive($in, rsGapInside($ctx, "/mnt/user/$share", $moment['parts'][$b], []));
    }
    foreach (['note.files_inner_gaps' => $in['sure'], 'note.files_empty_listed' => array_diff($in['maybe'], $in['sure'])] as $key => $list) {
        $list = array_unique(array_filter($list, fn ($x) => str_contains($x, '/')));
        if ($list) {
            $plan['notes'][] = ['key' => $key, 'warn' => true, 'params' => ['names' => implode(', ', $list)] + ($key === 'note.files_empty_listed' ? ['when' => rsKnownWhen($ctx, $share, $list)] : [])];
            if ($key === 'note.files_inner_gaps') {
                $plan['after'][] = ['key' => $key, 'params' => ['names' => implode(', ', $list)]];
            }
        }
    }
    if (count($from) > 1) {
        $plan['notes'][] = ['key' => 'note.files_union', 'params' => ['bases' => implode(' + ', $moment['holds'])]];
    }
    if ($moment['aside'] ?? null) {
        $plan['notes'][] = ['key' => 'note.files_from_aside', 'params' => ['aside' => (string) $moment['aside']]];
    }
    $step = ['do' => 'copy', 'fill' => true, 'share' => $share, 'from' => implode(' + ', $from), 'sources' => $from, 'to' => $to, 'within' => $to,
             'exclude' => array_values(array_unique(array_merge($e['own'], array_map('strval', array_keys($e['office'])), $e['gaps'])))]
        + (array_filter($tops) ? ['tops' => $tops] : []) + ($all && !$e['left'] ? ['names' => $names] : []);
    $guids = [];
    foreach (array_filter($snaps) as $k => $snap) {
        if (is_array(rsSnapReadWhich($from[$k]))) {              // one really mounted here: it must still be that very one when it is read
            $guids[$snap] = rsNamedLook($snap)['guid'] ?? '';
        }
    }
    if ($guids) {
        $step['guids'] = $guids;
    }

    // the sizes: entry by entry where the page lists them, else the whole folder at once
    $paths = $of = [];
    foreach ($all ? $plan['options']['entries'] : [] as $x) {
        array_push($paths, ...$x['paths']);
    }
    $paths = $paths ?: $from;
    foreach ($paths as $p) {
        foreach ($from as $k => $f) {
            $of[$p] ??= under($p, $f) ? $snaps[$k] : null;
        }
    }
    $sizes = rsSizes();
    $ratio = rsSnapRatios(array_values(array_unique(array_filter($of))));
    $scale = array_filter(array_map(fn ($s) => $s !== null ? ($ratio[$s] ?? 1.0) : 1.0, $of), fn ($x) => $x > 1.0);
    foreach ($paths as $p) {
        if (rsSizeOf($sizes, $p) === null) {
            rsDuQueue($p);
        }
    }
    $ds = rsShareDataset($share, (string) rsShareSpace($share, $ctx)['primary'], $ctx);
    $need = rsSizesNeed(array_values(array_unique($paths)), $sizes, $scale, $ds !== null && rsZfsCompresses($ds));
    if (!isset($step['names'])) {
        $plan['notes'][] = ['key' => 'note.fill_no_putback', 'params' => []];
    }
    // the share's own top folder: owner and rights as in the moment (2.0.1, F34) - Nextcloud won't start on a data folder open to all
    $root = rsShareRoot($plan, $moment, $to);
    if ($root !== null) {
        $step['root_set'] = $root;
    }
    $plan = rsFillSteps(rsFillRoom($plan, $share, $need, $ctx), $step, $places, $owner, [], $ctx);
    if (isset($moment['usb'])) {
        rsfUnitsNote($plan, $moment['usb'], [$share], $user);
    }
    return $plan;
}

/** The room for a fill, said before anything is copied: where Unraid puts it, and on the array that a file needs one disk */
function rsFillRoom(array $plan, string $share, array $need, array &$ctx): array
{
    $space = rsShareSpace($share, $ctx);
    $plan['sizes'] = $need + ['free' => $space['free'], 'what' => 'files'];
    if (($odd = rsZfsName($share, $space, $ctx)) !== null) {
        $plan['blockers'][] = $odd;
    }
    $n = (int) $need['need'];
    if (!$need['measuring'] && $space['free'] !== null && $n > $space['free'] * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $n, 'free' => $space['free']]];
    }
    $plan['notes'][] = ['key' => $space['secondary'] !== null ? 'note.files_place2' : 'note.files_place',
                        'params' => ['path' => "/mnt/user/$share", 'primary' => $space['primary'], 'secondary' => (string) $space['secondary']]];
    if (!$need['measuring'] && $space['secondary'] !== null && $space['primary_free'] !== null && $n > $space['primary_free']) {
        $plan['notes'][] = ['key' => 'note.files_overflow', 'params' => ['primary' => $space['primary'], 'secondary' => $space['secondary']]];
    }
    $disks = in_array('array', [$space['primary'], $space['secondary']], true) ? rsShareFrees('array', rsShareSettings(rsShareCfg($share, $ctx), $ctx), $ctx) : [];
    if (count($disks) > 1) {
        $plan['notes'][] = ['key' => 'note.fill_disks', 'params' => ['n' => count($disks), 'free' => max($disks)]];
    }
    return $plan;
}

/**
 * The steps around a fill's copy: no VM with its disk in there may run, what uses the share stops before and starts after it
 * ($left: what a broken-off copy before had already stopped) — and a Nextcloud's maintenance mode goes off again.
 */
function rsFillSteps(array $plan, array $step, array $places, array $owner, array $left, array &$ctx): array
{
    $share = $step['share'];
    $roots = array_values(array_unique(array_merge(["/mnt/user/$share"], array_map(fn ($p) => "/mnt/{$p['base']}/$share", $places))));
    $step['places'] = array_values(array_map(fn ($p) => (string) $p['live'], array_filter($places, fn ($p) => !$p['asleep'])));
    $vms = rsVmsUsing($roots);
    $said = [];
    if ($owner['kind'] === 'vm' && !in_array($owner['vm_state'], [null, 'shut off', 'missing'], true)) {
        $plan['blockers'][] = ['key' => 'restore_vm_running', 'params' => ['name' => $owner['name'], 'state' => (string) $owner['vm_state']]];
        $said[] = $owner['name'];
    }
    foreach ($vms as $v) {
        if ($v['state'] !== 'shut off' && !in_array($v['name'], $said, true)) {
            $plan['blockers'][] = ['key' => 'restore_vm_uses', 'params' => ['name' => $v['name'], 'state' => $v['state'], 'path' => $v['path']]];
        }
    }
    $off = array_values(array_column(array_filter($vms, fn ($v) => $v['state'] === 'shut off'), 'name'));
    if ($off) {
        $plan['notes'][] = ['key' => 'note.files_vms_off', 'params' => ['names' => implode(', ', $off)]];
    }
    [$users, $parents] = rsUsers($roots, $roots);
    if ($parents) {
        $plan['notes'][] = ['key' => 'note.files_parents', 'params' => ['names' => implode(', ', $parents)]];
    }
    $plan['stops'] = $users;
    $all = array_values(array_unique(array_merge($users, $left)));
    $steps = $vms ? [['do' => 'vms_off', 'paths' => $roots, 'names' => array_column($vms, 'name')]] : [];
    if ($users) {
        $steps[] = ['do' => 'stop', 'containers' => $users];
    }
    $steps[] = $step;
    if (is_array($step['root_set'] ?? null)) {
        $steps[] = $rootStep = rsShareRootStep($step['to'], $step['root_set'], isset($step['names']));
    }
    if ($all) {
        $steps[] = ['do' => 'start', 'containers' => $all, 'only_stopped' => true] + ($left ? ['also' => $left] : []);
        $plan['putback_pre'] = [['do' => 'stop', 'containers' => $all]];
        $plan['putback_post'] = [['do' => 'start', 'containers' => $all, 'only_stopped' => true]];
    }
    if (isset($rootStep) && empty($rootStep['no_undo'])) {
        $plan['putback_post'][] = rsShareRootBack($rootStep);
    }
    $plan['after'][] = ['key' => 'after.files_place', 'params' => ['path' => $step['to']]];
    rsGapAfter($plan);
    $config = fn (array $n): bool => rsFillHolds($step['sources'], (string) ($n['config'] ?? ''), $share);
    foreach (!empty($plan['moment']['ours']) || !empty($plan['moment']['kopia']) ? rsNcBack((array) ($owner['nextcloud'] ?? []), ["/mnt/user/$share"]) : [] as $n) {
        if ($config($n)) {
            $who = ['container' => (string) $n['container'], 'occ' => (string) $n['occ'], 'user' => (string) $n['user']];
            $steps[] = ['do' => 'maintenance_off'] + $who;
            if (rsnFacts($who) !== null) {                 // the text names a command: only with facts in their shape
                $plan['after'][] = ['key' => 'after.nextcloud_maintenance', 'params' => $who];
            }
        }
    }
    $plan['steps'] = $steps;
    return $plan;
}

/** Owner and rights of a folder in words: «33:100, 0770» (numbers: another server's names may mean somebody else here) */
function rsOwnerMode(array $r): string
{
    return sprintf('%d:%d, %04o', $r[1], $r[2], $r[0]);
}

/**
 * The top folder of a share in a moment, as [mode, uid, gid] (its first part's: the primary storage's) — null when it is as the
 * share's here ($live), or can't be told: Kopia gives a folder it has no word about to root, r-xr-xr-x, 1970. A foreign copy
 * never brings a set-uid or set-gid bit. The plan says it, before anything is copied.
 */
function rsShareRoot(array &$plan, array $moment, string $live, string $note = 'note.share_root'): ?array
{
    // an app's or VM's own Kopia source (its name begins with a dot): the share's folder in it is the engine's `mkdir`, owned by
    // whoever Kopia writes as - never taken over nor recommended (the code review, 5)
    if (preg_match('/^kopia:(.+)$/D', (string) ($moment['id'] ?? ''), $m) && preg_match(RS_ID_PATTERN, $m[1]) && str_starts_with(rsStr(rsJournal($m[1])['target']['source'] ?? ''), '.')) {
        return null;
    }
    $base = $moment['holds'][0] ?? array_key_first($moment['parts']);
    $real = rsSnapReal((string) ($moment['parts'][$base]['path'] ?? ''));
    $st = $real === null ? false : rsfRead($real, function () use ($real): array|false {
        clearstatcache(true, $real);
        return is_dir($real) && !is_link($real) ? @stat($real) : false;
    });
    rsSnapReadRelease();
    clearstatcache(true, $live);
    $now = @stat($live);
    // … nor one that nobody chose: in a source of an app or VM of its own, or a share mounted split, the engine's `mkdir` made this
    // folder (root:root). Taken over, nobody could write into the share any more (the code review, 5)
    if ($st && !empty($moment['kopia']) && empty($moment['partner']) && $st['uid'] === 0 && $st['gid'] === 0) {
        return null;
    }
    if (!$st || !$now || ($st['uid'] === 0 && ($st['mode'] & 07777) === 0555 && $st['mtime'] < 31536000)) {
        return null;
    }
    $foreign = rsForeignPath((string) $moment['parts'][$base]['path']);
    $then = [$st['mode'] & ($foreign || isset($moment['usb']) ? 03777 : 07777), $st['uid'], $st['gid']];      // setgid passes a folder's group on, as rsfForeignOpts(); setuid never from elsewhere
    $is = [$now['mode'] & 07777, $now['uid'], $now['gid']];
    if ($then === $is) {
        return null;
    }
    $path = '/mnt/user/' . basename($live);
    $plan['notes'][] = ['key' => $note, 'warn' => $note !== 'note.share_root', 'params' => ['path' => $path, 'now' => rsOwnerMode($is), 'then' => rsOwnerMode($then),
        'command' => sprintf('chown %d:%d %s && chmod %04o %s', $then[1], $then[2], shellQuote($path), $then[0], shellQuote($path))]];
    return $then;
}

/** The step that gives a share's top folder its owner and rights back; $undo: «Put back» gives it those of now again */
function rsShareRootStep(string $to, array $root, bool $undo): array
{
    return ['do' => 'share_root', 'path' => $to, 'root' => $root, 'then' => rsOwnerMode($root), 'within' => $to] + ($undo ? [] : ['no_undo' => true]);
}

/**
 * ... and its way back: the very last step of «Put back», after everything is started again (`putback_post`). A way back to
 * 2.0.0, which doesn't know this step, has then put back all the rest before it stops there (the review, R7).
 */
function rsShareRootBack(array $step): array
{
    clearstatcache(true, $step['path']);
    $st = @stat($step['path']);
    $was = $st ? [$st['mode'] & 07777, $st['uid'], $st['gid']] : $step['root'];
    return ['do' => 'share_root', 'path' => $step['path'], 'root' => $was, 'then' => rsOwnerMode($was), 'within' => $step['path'], 'no_undo' => true];
}

/** ... only where the restore came to its step and changed something, back to what it found then */
function rsShareRootPost(array $post, array $j): array
{
    $was = null;
    foreach ((array) ($j['steps'] ?? []) as $s) {
        $was = ($s['do'] ?? '') === 'share_root' && in_array($s['state'] ?? '', ['ok', 'warning'], true) && is_array($s['was'] ?? null) && $s['was'] !== $s['root'] ? $s['was'] : $was;
    }
    return array_values(array_filter(array_map(fn ($s) => ($s['do'] ?? '') !== 'share_root' ? $s : ($was === null ? null : ['root' => $was, 'then' => rsOwnerMode($was)] + $s), $post)));
}

/** ... done: through /mnt/user, where Unraid gives it to every disk and pool the share lies on. Not taken: said, with the command */
function rsDoShareRoot(array &$j, array $s): array
{
    $root = array_map('intval', array_values((array) ($s['root'] ?? [])));
    $path = (string) ($s['path'] ?? '');
    $dest = officeUnraidPath($path);
    clearstatcache();
    $st = @stat($dest);
    if (count($root) !== 3 || !is_dir($dest) || !$st || rsStepLink($s, [$path]) !== null) {
        return rsFail('gone', ['path' => $path]);
    }
    $was = [$st['mode'] & 07777, $st['uid'], $st['gid']];
    rsFillRoot($dest, $root);
    clearstatcache();
    $st = @stat($dest);
    if (!$st || [$st['mode'] & 07777, $st['uid'], $st['gid']] !== $root) {
        return ['state' => 'warning', 'note' => 'share_root_failed', 'was' => $was,
                'params' => ['path' => $path, 'command' => sprintf('chown %d:%d %s && chmod %04o %s', $root[1], $root[2], shellQuote($path), $root[0], shellQuote($path))]];
    }
    return ['state' => 'ok', 'was' => $was];
}

/** Does the moment hold this folder of the share (a Nextcloud's config), in any of its parts? */
function rsFillHolds(array $sources, string $path, string $share): bool
{
    $hit = false;
    foreach (str_starts_with($path, "/mnt/user/$share/") ? $sources : [] as $s) {
        $real = rsSnapReal($s . substr($path, strlen("/mnt/user/$share")));
        $hit = $hit || ($real !== null && rsfRead($real, fn (): bool => rsThere($real)));
    }
    rsSnapReadRelease();
    return $hit;
}

// --------------------------------------------------------------------- continuing

/** This boot's id: another one means the server went down in between (a power cut: what was written last may be empty) */
function rsBootId(): string
{
    return trim((string) @file_get_contents($GLOBALS['rs']['boot_id'] ?? '/proc/sys/kernel/random/boot_id'));
}

/**
 * Is this copy's own rsync still writing into this folder (its job was killed, it wasn't)? Its own: the one that moves what it
 * finds in its way into $side (`--backup-dir=<side>`; none given: any fill's). Never anybody else's rsync into the share — a
 * user script that pushes files there by rsync is no reason to wait, and none to leave what the copy moved aside unsaid.
 */
function rsFillWriter(string $to, ?string $side = null): bool
{
    $args = ["$to/", officeUnraidPath($to) . '/'];
    foreach (glob(($GLOBALS['rs']['proc'] ?? '/proc') . '/[0-9]*/cmdline') ?: [] as $f) {
        $a = explode("\0", rtrim((string) @file_get_contents($f), "\0"));
        $own = array_filter($a, fn ($x) => $side !== null ? $x === "--backup-dir=$side" : str_starts_with($x, '--backup-dir=.uso-saved-'));
        if (basename($a[0]) === 'rsync' && $own && array_intersect($args, $a)) {
            return true;
        }
    }
    return false;
}

/**
 * Ended really? An rsync that was told to end is gone before its receiver is: it still finishes its file. Waited for, half a
 * minute at the most — nothing is tidied up, and nobody told that the copy ended, under a file being written.
 */
function rsFillQuiet(string $to, ?string $side = null): bool
{
    for ($n = 0; $n < (int) ($GLOBALS['rs']['fill_quiet'] ?? 300); $n++) {
        if (!rsFillWriter($to, $side)) {
            return true;
        }
        usleep(100000);
    }
    return false;
}

/**
 * What lies in the copy's side folder (rsFillBack()) right now, as names in the share: «<side>/<rel>» — files and links, at
 * most $max; never through a link, never a folder of another name.
 *
 * @return list<string>
 */
function rsFillSide(string $dest, string $side, int $max = RS_MISSED_MAX): array
{
    $root = "$dest/$side";
    clearstatcache(true, $root);
    if (!str_starts_with($side, '.uso-saved-') || !rsCleanPath("/$side") || is_link($root) || !is_dir($root)) {
        return [];
    }
    $out = [];
    $stack = [$root];
    while ($stack && count($out) < $max) {
        $d = array_pop($stack);
        foreach (@scandir($d) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            if (is_dir("$d/$n") && !is_link("$d/$n")) {
                $stack[] = "$d/$n";
            } elseif (count($out) < $max) {
                $out[] = $side . substr("$d/$n", strlen($root));
            }
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

/**
 * «Continue copying…» ({id}: the restore whose copy broke off): the same copy out of the same moment goes on. A restore of
 * its own, so that each has its journal; the one before says who went on with it.
 */
function rsPlanContinue(array $r, string $stamp): array
{
    $id = textField($r, 'id');
    $j = rsJournal($id);
    if (!$j) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    $wake = array_key_exists('wake', $r) && boolField($r, 'wake');
    $plan = rsPlanBase('files', (string) $j['what'], ['continue' => $id, 'wake' => $wake] + (array) $j['target']);
    $plan['continue_of'] = $id;
    $plan['method'] = 'swap';
    $plan['fill'] = true;
    // the step as it was planned: in the journal of a job that was killed its paths are those of a mount that is gone
    // (rsSnapReadStep()); from the journal only how far it came
    $orig = (array) readJson(rsDir($id) . '/plan.json');
    $step = null;
    $begun = [];
    foreach (officeFillOpen($j) ? (array) $j['steps'] : [] as $k => $s) {
        if ($step === null && !empty($s['fill']) && !empty($orig['steps'][$k]['fill'])) {
            $step = $orig['steps'][$k];
            $begun = (array) ($s['begun'] ?? $s['continue'] ?? []);
        }
    }
    if ($step === null) {
        $plan['blockers'][] = ['key' => 'restore_continue_not', 'params' => []];
        return $plan;
    }
    $share = (string) $step['share'];
    $ctx = rsFillContext();
    $now = rsShareNow($share, $ctx);
    if ($now['state'] === 'missing') {
        $plan['blockers'][] = ['key' => 'restore_share_missing', 'params' => ['share' => $share]];
        return $plan;
    }
    $sleeping = fn (): array => array_values(array_filter(rsShareBases($share, $ctx), fn ($b) => baseAsleep((string) $b, $ctx['asleep'] ?? [])));
    $woke = $wake ? rsWake($sleeping(), $ctx) : ['woken' => []];
    $asleep = $sleeping();
    $plan['options'] = ['moments' => [], 'asleep' => $asleep, 'woken' => $woke['woken']];
    if ($asleep) {
        $plan['blockers'][] = ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $asleep)]];
        return $plan;
    }
    // the very same source: that snapshot (never another one of the name), or the folder brought back elsewhere - on a USB
    // disk of plain files: the disk opened first (not plugged in, asleep: said), the state looked at again by the plan's wrap
    foreach ((array) $step['sources'] as $s) {
        $at = rsfUnder((string) $s);
        foreach ($at === null ? [] : rsfKeys() as $key => $k) {
            if ($k['tid'] === $at[0]) {
                try {
                    rsfHold((string) $key, $wake);
                } catch (Problem $p) {
                    $plan['blockers'][] = ['key' => $p->key, 'params' => $p->params + ['name' => (string) $k['name']]];
                    $plan['options']['asleep'] = $p->key === 'restore_files_asleep' ? [(string) $k['name']] : $plan['options']['asleep'];       // «wake» offered
                    return $plan;
                }
            }
        }
        $real = rsSnapReal((string) $s, 'plan');
        if ($real === null || !rsfRead($real, fn (): bool => is_dir($real))) {
            $plan['blockers'][] = ['key' => 'restore_continue_gone', 'params' => ['path' => (string) $s]];
            return $plan;
        }
    }
    foreach ((array) ($step['guids'] ?? []) as $snap => $guid) {
        if ((rsNamedLook((string) $snap)['guid'] ?? null) !== $guid) {
            $plan['blockers'][] = ['key' => 'restore_continue_gone', 'params' => ['path' => (string) $snap]];
            return $plan;
        }
    }
    if (rsFillWriter((string) $step['to'], is_string($begun['side'] ?? null) ? $begun['side'] : null)) {
        $plan['blockers'][] = ['key' => 'restore_continue_writer', 'params' => ['path' => (string) $step['to']]];
    }
    $plan['moment'] = $orig['moment'] ?? null;
    $plan['notes'][] = ['key' => 'note.fill_continue', 'params' => ['when' => (int) ($j['finished'] ?? $j['created'])]];
    if (!isset($step['names'])) {
        $plan['notes'][] = ['key' => 'note.fill_no_putback', 'params' => []];
    }
    // the rest: what it needed less the share of it that was copied (by what rsync counted: the files' own sizes)
    $need = (array) ($j['sizes_all'] ?? $j['sizes'] ?? []) + ['need' => 0, 'apparent' => 0];
    $part = (int) $need['apparent'] > 0 ? min(1.0, max(0, (int) ($begun['done'] ?? 0)) / (int) $need['apparent']) : 0.0;
    $plan['sizes_all'] = ['need' => (int) $need['need'], 'apparent' => (int) $need['apparent']];
    $plan = rsFillRoom($plan, $share, ['need' => (int) round((int) $need['need'] * (1 - $part)), 'measuring' => false], $ctx);
    // put back meanwhile (only what he had stopped was started again): whatever is stopped now, someone else stopped
    $left = in_array($j['putback']['result'] ?? '', ['ok', 'warnings'], true) ? [] : rsLeftStopped($j);
    $step['continue'] = ['left' => $left] + $begun;
    if (!empty($step['names'])) {
        $step['undo'] = rsFillUndo($step, (string) $step['to']);        // from the start: ended before its copy, «Put back» is here all the same
    }
    $owner = rsFillOwner((string) ($j['target']['path'] ?? "/mnt/user/$share")) ?? ['kind' => 'share', 'name' => $share, 'id' => $share, 'vm_state' => null];
    $plan = rsFillSteps($plan, $step, rsLocate("/mnt/user/$share", $ctx), $owner, $left, $ctx);
    if (isset($plan['moment']['usb'])) {
        rsfUnitsNote($plan, $plan['moment']['usb'], [$share], rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/'));
    }
    return $plan;
}

/** A fresh look for a plan of his (the tests': $GLOBALS['rs']['fill_ctx']) */
function rsFillContext(): array
{
    return isset($GLOBALS['rs']['fill_ctx']) ? ($GLOBALS['rs']['fill_ctx'])() : rsContext(backupReadSettings(BACKUP_DATA_DIR . '/settings.ini'));
}

function rsFillOwner(string $path): ?array
{
    $state = isset($GLOBALS['rs']['fill_ctx']) ? null : rsScan();
    return $state !== null ? rsUnitOwner($state, $path) ?? rsShareOwner($state, $path) : null;
}

// --------------------------------------------------------------------- the copy

/** «Put back» of a fill: each entry it copied to the top goes aside, when the plan knew them all */
function rsFillUndo(array $s, string $to): array
{
    return rsWithinUndo(array_map(fn ($n) => ['do' => 'aside', 'path' => "$to/$n", 'to' => rsBeside("$to/$n", 'putback-{T}'), 'optional' => true], (array) ($s['names'] ?? [])), $s);
}

/**
 * The fill's copy step. The first time the share must be empty. Continued (`continue`: the `begun` of the copy that broke
 * off), in this order: its rsync's own half files go; after another boot everything written since the last checkpoint is
 * read and compared, not believed by size and time (with --sparse a file a power cut emptied has both right); then rsync
 * goes on. Both times no name that is there is written over (--ignore-existing): rsync puts a file into its place only once
 * it is whole, so a file that is there counts, or is someone's. One saved after rsync looked and before it got there is
 * moved away by it (--backup-dir) and comes back (rsFillBack()). At the end both sides are looked at once more: what isn't
 * as in the source is named, and only a copy without such names is «ok».
 */
function rsDoFill(array &$j, int $i): array
{
    $s = $j['steps'][$i];
    $to = (string) $s['to'];
    $dest = officeUnraidPath($to);              // an exclusive share's link to its pool: rsync refuses it (rsDoCopy())
    $from = array_values(array_map(fn ($x) => rtrim((string) $x, '/'), (array) $s['sources']));
    $was = is_array($s['continue'] ?? null) ? $s['continue'] : null;
    clearstatcache();
    foreach ($from as $k => $x) {
        if ($x === '' || !is_dir($x)) {
            return rsFail('gone', ['path' => $x]);
        }
        $top = $s['tops'][$k] ?? null;
        if (is_link($x) || (is_string($top) && $top !== '' && rsLinkBelow($top, $x))) {
            return rsFail('path_link', ['path' => $to, 'link' => $x]);
        }
    }
    if (($link = rsStepLink($s, [$to])) !== null) {
        return rsFail('path_link', ['path' => $to, 'link' => $link]);
    }
    if (!$from || !is_dir($dest)) {
        return rsFail('gone', ['path' => $to]);
    }
    foreach ($was === null ? array_merge([$dest], (array) $s['places']) : [] as $x) {
        if (rsDirHasEntries((string) $x)) {
            return rsFail('exists', ['path' => $to]);        // not empty any more since the preview
        }
    }
    if ($was !== null && rsFillWriter($to, is_string($was['side'] ?? null) ? $was['side'] : null)) {
        return rsFail('copy_failed', ['path' => $to], 'an rsync still writes there');
    }

    // what a restore that goes on with this one needs, on the disk before the first file
    $st = (array) @stat($dest);
    $boot = rsBootId();
    $b = ['since' => (int) ($was['since'] ?? time()), 'check' => (int) ($was['check'] ?? time()), 'boot' => $boot, 'done' => (int) ($was['done'] ?? 0),
          'doubt' => $was !== null && (!empty($was['doubt']) || ($was['boot'] ?? '') !== $boot),
          'root' => $was['root'] ?? [$st['mode'] & 07777, $st['uid'], $st['gid']], 'side' => $was['side'] ?? '.uso-saved-' . $j['id']];
    $j['steps'][$i]['begun'] = $b;
    $j['steps'][$i]['undo'] = $undo = rsFillUndo($s, $to);
    rsJournalWrite($j);
    run(['sync', rsDir($j['id']) . '/journal.json', rsDir($j['id'])], 120);

    $foreign = !empty($s['foreign']) || array_filter($from, fn ($x) => rsForeignPath($x));
    $opts = array_merge($foreign ? rsfForeignOpts($from) : [], array_map(fn ($n) => '--exclude=' . rsPattern((string) $n), (array) ($s['exclude'] ?? [])));
    $foreign && rsfForeignSay($j, $from);
    $args = array_merge(array_map(fn ($x) => "$x/", $from), ["$dest/"]);
    $acl = rsAclArgs($dest);
    $total = (int) ($j['sizes']['need'] ?? 0) ?: null;
    $target = !empty($s['target']);
    $tick = rsFillTick($j, $i, $dest, $was !== null);
    $fail = fn (string $why): array => rsFail('copy_failed', ['path' => $to], empty($GLOBALS['rsStop']) ? $why : 'stopped') + ['undo' => $undo];
    $never = ['--ignore-existing', '--backup', '--backup-dir=' . $b['side']];
    $back = $unsure = [];
    try {
        if ($was !== null) {
            $back = rsFillBack($j, $from, $dest, $b['side'], $b['root']);
            rsFillTemps($j, $from, $dest, $b['since'], $b['doubt']);
            if ($b['doubt']) {
                $unsure = rsFillAgain($j, $i, $from, $dest, $b['check'], $acl, array_merge($opts, array_slice($never, 1)), $target, $tick);
                $ours = rsFillBack($j, $from, $dest, $b['side'], $b['root']);
                $back = array_merge($back, $ours);
                if ($unsure === null) {
                    return $fail('what was written last could not be compared');
                }
                // names only this comparing can tell: a copy that breaks off again has to make it again
                $j['steps'][$i]['begun']['doubt'] = $ours || $unsure;
                rsJournalWrite($j);
            }
            $there = rsFillTheirs($j, array_merge($acl, $opts), $from, $dest, $b['doubt'] ? $b['check'] : null);
            if ($there === null) {
                return $fail('what is there could not be compared');
            }
            if ($there['kept'] || $there['dirs']) {
                $list = rsDir($j['id']) . "/exclude-$i";
                writeAtomic($list, implode("\0", array_map('rsPattern', array_merge($there['kept'], $there['dirs']))) . "\0", 0600, 0, 0);
                array_push($never, '--from0', "--exclude-from=$list");
            }
        }
        [$exit, $said, $acl] = rsRsync($j, $i, $acl, array_merge($opts, $never), $args, $total, $tick);
        $back = array_merge($back, rsFillBack($j, $from, $dest, $b['side'], $b['root']));
        $missed = $exit === 23 && $target ? rsMissed($j, $i, array_merge($acl, $opts, $never), $from, $dest, $said) : null;
        if ($exit !== 0 && $exit !== 24 && $missed === null) {
            return rsFail('copy_failed', ['path' => $to, 'exit' => $exit], 'rsync exit ' . $exit) + ['undo' => $undo];
        }
        $end = rsFillTheirs($j, array_merge($acl, $opts), $from, $dest, null, $missed ?? []);
        if ($end === null) {
            return $fail('what is there could not be compared');
        }
        if (($missed || $unsure) && !rsfAnswers($from)) {
            return $fail('the USB disk does not answer any more');        // not a few bad files: the rest is still to come («Continue copying…»)
        }
        // whole: and on the disks before it is called so
        $out = rsDir($j['id']) . '/look.txt';
        if (rsIntoFile($j, array_merge(['sync', '-f'], array_filter((array) $s['places'], 'is_dir') ?: [$dest]), $out) !== 0) {
            return $fail('sync');
        }
        @unlink($out);
    } finally {
        rsFillRoot($dest, $b['root']);
    }
    // whatever still lies in the side now is someone's, whoever left it there (a copy before this one, an rsync that would not
    // end): named with the rest - the step is never «ok» with it
    $side = rsFillSide($dest, $b['side']);
    foreach (array_diff($side, $back) as $n) {
        rsLog($j['id'], '  saved in the share while the copy got there - still in ' . rsNameShown((string) $n));
    }
    return rsFillResult($j, $i, $from, $exit, ['missed' => $missed ?? [], 'unsure' => array_values(array_diff($unsure, $missed ?? [])),
        'kept' => rsNamesSorted(array_merge($end['kept'], $end['gone'], $back, $side)), 'kept_dirs' => array_map(fn ($d) => "$d/", $end['dirs'])]) + ['undo' => $undo];
}

/** @return list<string> */
function rsNamesSorted(array $names): array
{
    $names = array_values(array_unique(array_map('strval', $names)));
    sort($names, SORT_STRING);
    return $names;
}

/** How a fill ended: ok, or a warning for each thing that isn't as in the source — the first as the step's note, the others in `more` */
function rsFillResult(array &$j, int $i, array $from, int $exit, array $names): array
{
    $notes = [];
    foreach (['missed' => "not copied, it can't be read", 'unsure' => "copied before the server went down, and it can't be read any more to compare",
              'kept' => 'left as it is in the share', 'kept_dirs' => 'not copied, with all that is in it - something else of that name is there'] as $key => $log) {
        if ($names[$key]) {
            $notes[] = rsNamesResult($j, $i, $key, $names[$key], $log);
        }
    }
    $gaps = rsSubvolGaps($from);
    if ($gaps === null || $gaps) {
        $notes[] = ['state' => 'warning', 'note' => $gaps === null ? 'copy_gaps_unknown' : 'copy_gaps', 'params' => ['names' => rsNamesSome((array) $gaps)]];
    }
    if ($exit === 24) {
        $notes[] = ['state' => 'warning', 'note' => 'copy_vanished'];
    }
    $first = array_shift($notes);
    return ($first ?? ['state' => 'ok']) + ($notes ? ['more' => array_map(fn ($n) => ['note' => $n['note'], 'params' => $n['params'] ?? []], $notes)] : []);
}

/** The share's own top folder keeps its mode and owner: rsync gives it the copied folder's (one Kopia brought back is root's alone) */
function rsFillRoot(string $dest, array $root): void
{
    clearstatcache(true, $dest);
    $st = @stat($dest);
    if ($st && count($root) === 3 && [$st['mode'] & 07777, $st['uid'], $st['gid']] !== array_map('intval', $root)) {
        @chown($dest, (int) $root[1]);
        @chgrp($dest, (int) $root[2]);
        @chmod($dest, (int) $root[0]);
    }
}

/**
 * While rsync copies: how much came over so far, and every RS_FILL_SYNC seconds a checkpoint — everything written brought
 * onto the disks, and only then the moment it began noted. The sync runs beside: nothing here waits for a slow disk, and one
 * that failed notes nothing. While what was written before a power cut is in doubt there is none: a comparing that breaks
 * off begins again where everything was sure.
 */
function rsFillTick(array &$j, int $i, string $dest, bool $rest): callable
{
    $base = (int) $j['steps'][$i]['begun']['done'];
    $every = (float) ($GLOBALS['rs']['fill_sync'] ?? RS_FILL_SYNC);
    $places = array_values(array_filter((array) $j['steps'][$i]['places'], 'is_dir')) ?: [$dest];
    $last = hrtime(true) / 1e9;
    $rooted = 0.0;
    $sync = null;
    $at = 0;
    return function (array $prog) use (&$j, $i, $dest, $rest, $base, $every, $places, &$last, &$rooted, &$sync, &$at): array {
        $b = &$j['steps'][$i]['begun'];
        $now = hrtime(true) / 1e9;
        $b['done'] = max($b['done'], $base + (int) $prog['done']);
        if (time() < $b['check']) {
            $b['check'] = time() - 2;                       // the clock was set back: files written now are older than the checkpoint
        }
        if ($now - $rooted >= 2) {
            $rooted = $now;
            rsFillRoot($dest, $b['root']);
        }
        if ($sync !== null && !($st = proc_get_status($sync))['running']) {
            $b['check'] = $st['exitcode'] === 0 && !$b['doubt'] ? min($at, time()) : $b['check'];
            proc_close($sync);
            $sync = null;
        }
        if ($sync === null && !$b['doubt'] && $now - $last >= $every) {
            $last = $now;
            $at = time();
            $null = ['file', '/dev/null', 'r+'];
            $sync = proc_open(array_merge([$GLOBALS['rs']['sync_bin'] ?? 'sync', '-f'], $places), [$null, $null, $null], $pipes, '/', rsEnv()) ?: null;
        }
        if ($rest) {
            // rsync counts in percent of everything, also of what was there before: the rest's own percent instead
            $prog['percent'] = $prog['total'] ? min(99, intdiv(100 * (int) $prog['done'], (int) $prog['total'])) : null;
        }
        return $prog;
    };
}

/** @return list<string>|null  what find names below $dest (-printf %P), null when it could not look everywhere */
function rsFillFind(array &$j, string $dest, array $what): ?array
{
    $out = rsDir($j['id']) . '/look.txt';
    $exit = rsIntoFile($j, array_merge(['find', "$dest/", '-xdev', '-type', 'f'], $what, ['-printf', '%P\0']), $out);
    $all = array_values(array_filter(explode("\0", (string) @file_get_contents($out)), fn ($x) => $x !== ''));
    @unlink($out);
    return $exit === 0 ? $all : null;
}

/** Is what lies at $dst by type, size and time what the copy makes of $src? */
function rsFillSame(string $src, string $dst): bool
{
    $s = @lstat($src);
    $d = @lstat($dst);
    $type = $s ? $s['mode'] & 0170000 : 0;
    if (!$d || $type !== ($d['mode'] & 0170000)) {
        return false;
    }
    // a time the share's file system can't hold (before 1901, after 2038 on an older XFS) says nothing
    $time = $s['mtime'] === $d['mtime'] || $s['mtime'] <= -2147483648 || $s['mtime'] >= 2147483647;
    return $type === 0100000 ? $time && $s['size'] === $d['size'] : ($type === 0120000 ? @readlink($src) === @readlink($dst) : $type === 0040000 || $s['rdev'] === $d['rdev']);
}

/**
 * Is $file no more than a part of $src — its beginning, byte for byte ($zeros: or blocks a power cut emptied, whole or at their end)? Then it is the
 * copy's own and nobody's work. Anything else in it, or a source that can't be read: no.
 */
function rsFillPart(array &$j, string $file, string $src, bool $zeros): bool
{
    $s = @lstat($src);
    $d = @lstat($file);
    if (!$s || !$d || ($s['mode'] & 0170000) !== 0100000 || ($d['mode'] & 0170000) !== 0100000 || $d['size'] > $s['size'] || !($a = @fopen($file, 'r'))) {
        return false;
    }
    $b = @fopen($src, 'r');
    for ($at = 0, $same = $b !== false; $same && $at < $d['size']; $at += 1 << 20) {
        $x = (string) @stream_get_contents($a, 1 << 20);
        $y = $x !== '' ? (string) @stream_get_contents($b, strlen($x)) : '';
        $same = strlen($x) === min(1 << 20, $d['size'] - $at) && strlen($y) === strlen($x) && empty($GLOBALS['rsStop']);
        for ($k = 0; $same && $x !== $y && $k < strlen($x); $k += 4096) {
            $block = substr($x, $k, 4096);
            $same = $block === ($of = substr($y, $k, 4096)) || ($zeros && str_starts_with($of, rtrim($block, "\0")));
        }
        rsBeat($j);
    }
    fclose($a);
    if ($b) {
        fclose($b);
    }
    return $same;
}

/**
 * The half files a killed rsync left: .<name>.XXXXXX beside where <name> goes, written since the copy began, still root's
 * alone as rsync makes them — and only where the moment has that <name>, not a file called so itself, and the file holds
 * nothing but the beginning of that <name>. A name alone proves nothing: an app makes .app.db.sqlite beside its app.db.
 */
function rsFillTemps(array &$j, array $from, string $dest, int $since, bool $doubt): void
{
    foreach (rsFillFind($j, $dest, ['-user', '0', '-name', '.*.??????', '-newerct', '@' . ($since - 2)]) ?? [] as $rel) {
        $st = @lstat("$dest/$rel");
        if (!$st || ($st['mode'] & 077) !== 0 || !preg_match('/^(\..+)\.[A-Za-z0-9]{6}$/sD', basename($rel), $m) || rsFromWhich($from, $rel) !== null) {
            continue;
        }
        $in = dirname($rel) === '.' ? '' : dirname($rel) . '/';
        $of = array_filter([rsFromWhich($from, $in . substr($m[1], 1)), rsFromWhich($from, $in . $m[1])]);       // .x.XXXXXX is x's, or .x's
        foreach (!$of && strlen(basename($rel)) > 240 ? $from : [] as $s) {
            foreach (@scandir(rtrim("$s/$in", '/')) ?: [] as $n) {                                  // a long name is cut for it
                if (str_starts_with($n, substr($m[1], 1)) || str_starts_with($n, $m[1])) {
                    $of[] = "$s/$in$n";
                }
            }
        }
        foreach ($of as $src) {
            if (rsFillPart($j, "$dest/$rel", $src, $doubt) && @unlink("$dest/$rel")) {
                rsLog($j['id'], '  half file of the copy before taken away: ' . rsNameShown($rel));
                continue 2;
            }
        }
        if ($of) {
            rsLog($j['id'], '  looks like a half file, but holds something else - left there: ' . rsNameShown($rel));
        }
    }
}

/**
 * What rsync moved away because it was there by the time a file got to its place ($side, a folder in the share): someone
 * saved it after rsync had looked. It goes back to its name, the copy's file there goes. What was the copy's own (a file a
 * power cut emptied, compared and copied again) is taken away. Was the name saved once more since, or its folder removed:
 * the earlier one stays where it is.
 *
 * @return list<string>  what is someone's, where it lies now
 */
function rsFillBack(array &$j, array $from, string $dest, string $side, ?array $like = null): array
{
    $root = "$dest/$side";
    if (!rsFillQuiet($dest, $side)) {
        // the copy's own rsync won't end: nothing is moved under it - but what it moved aside is someone's, and is named
        $left = rsFillSide($dest, $side);
        rsLog($j['id'], "  the copy's rsync still writes - what it moved to $side comes back with «Continue copying…»");
        foreach ($left as $n) {
            rsLog($j['id'], '  saved in the share while the copy got there - still in ' . rsNameShown($n));
        }
        return $left;
    }
    if (!str_starts_with($side, '.uso-saved-') || !rsCleanPath("/$side") || is_link($root) || !is_dir($root)) {
        return [];
    }
    $out = [];
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME), RecursiveIteratorIterator::CHILD_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
    foreach (iterator_to_array($all, false) as $path) {
        $path = (string) $path;
        $rel = substr($path, strlen($root) + 1);
        clearstatcache();
        if (is_dir($path) && !is_link($path)) {
            // what stays is the person's to take away, over SMB too: rsync made the folder root's alone to change
            if (!@rmdir($path) && $like !== null && count($like) === 3) {
                @chown($path, (int) $like[1]);
                @chgrp($path, (int) $like[2]);
                @chmod($path, (int) $like[0]);
            }
            continue;
        }
        $src = rsFromWhich($from, $rel);
        if ($src !== null && is_file($path) && !is_link($path) && rsFillSame($src, $path) && rsFillPart($j, $path, $src, true)) {
            @unlink($path);
            continue;
        }
        $at = @lstat("$dest/$rel");
        $free = $at === false || ($src !== null && !is_dir("$dest/$rel") && rsFillSame($src, "$dest/$rel"));
        $back = $free && @rename($path, "$dest/$rel");
        $out[] = $back ? $rel : "$side/$rel";
        // why it stays: the real reason (a folder at its name now, its folder gone, saved once more)
        $why = match (true) {
            $back => '',
            $at !== false && ($at['mode'] & 0170000) === 0040000 => 'a folder lies at its name now',
            $at === false && !is_dir(dirname("$dest/$rel")) => 'its folder is gone',
            $at === false => 'it could not be put back',
            default => 'saved again since',
        };
        rsLog($j['id'], $back ? '  saved in the share while the copy got there - the saved one is back: ' . rsNameShown($rel)
            : "  saved in the share while the copy got there, $why - the earlier one stays in " . rsNameShown("$side/$rel"));
    }
    if (!@rmdir($root) && $like !== null && count($like) === 3) {
        @chown($root, (int) $like[1]);
        @chgrp($root, (int) $like[2]);
        @chmod($root, (int) $like[0]);
    }
    return $out;
}

/**
 * After another boot: what was written since the last checkpoint is read whole on both sides and copied again where it
 * differs (what it replaces goes to the side: rsFillBack() tells an emptied file from someone's). One that can't be read at
 * the source (a target's bad sector) stays — it may be the last good one — and is named.
 *
 * @return list<string>|null  those that could not be compared; null when the comparing did not end
 */
function rsFillAgain(array &$j, int $i, array $from, string $dest, int $check, array $acl, array $opts, bool $target, callable $tick): ?array
{
    $lists = $unsure = [];
    $found = rsFillFind($j, $dest, ['-newerct', '@' . ($check - 2)]);
    foreach ($found ?? [] as $rel) {
        foreach ($from as $k => $src) {
            if (@lstat("$src/$rel") !== false) {
                if (is_file("$src/$rel") && rsFillSame("$src/$rel", "$dest/$rel")) {
                    $lists[$k][] = $rel;
                }
                break;
            }
        }
    }
    rsLog($j['id'], '  the server went down during the copy: ' . array_sum(array_map('count', $lists)) . ' file(s) written last are compared');
    foreach ($lists as $k => $rels) {
        $list = rsDir($j['id']) . "/again-$k";
        writeAtomic($list, implode("\0", $rels) . "\0", 0600, 0, 0);
        [$exit, $said] = rsRsync($j, $i, $acl, array_merge($opts, ['--checksum', '--from0', "--files-from=$list"]), ["{$from[$k]}/", "$dest/"], null,
            fn (array $p): array => ['done' => 0, 'percent' => null] + $tick(['done' => 0] + $p));
        @unlink($list);
        $r = $exit === 23 && $target ? rsMissedRead(rsDir($j['id']) . '/log.txt', $said, [$from[$k]]) : null;
        array_push($unsure, ...array_map('strval', array_keys(($r['files'] ?? []) + ($r['dirs'] ?? []))));
        if ($exit !== 0 && $r === null) {
            return null;
        }
    }
    return $found !== null ? $unsure : null;
}

/**
 * What in the share isn't as in the source, by one more look of rsync's that copies nothing:
 *   - before a continued copy ($missed null): `kept` what lies there and isn't what the copy wrote — another time, another
 *     size, something else of that name —, `dirs` folders of the source in whose place something else lies. $halves: the last
 *     checkpoint of a copy a power cut ended: a file written since, shorter, with nothing of its own in it goes.
 *   - after the copy ($missed: what could not be read, named already): the same, and `gone`: what isn't there (removed
 *     meanwhile). Two names of one file that a continued copy made two files of are one again.
 * Null when it could not be looked at.
 *
 * @param list<string>|null $missed
 * @return array{kept: list<string>, dirs: list<string>, gone: list<string>}|null
 */
function rsFillTheirs(array &$j, array $opts, array $from, string $dest, ?int $halves, ?array $missed = null): ?array
{
    $kept = $dirs = $gone = [];
    $known = array_fill_keys(array_map(fn ($x) => rtrim((string) $x, '/'), $missed ?? []), true);
    $left = rsLook($j, $opts, array_merge(array_map(fn ($x) => "$x/", $from), ["$dest/"]), $exit, $said);
    clearstatcache();
    foreach ($left as [$what, $rel, $of]) {
        $path = "$dest/$rel";
        $d = @lstat($path);
        $src = rsFromWhich($from, $rel);
        $s = $src !== null ? @lstat($src) : false;
        if (!$s || (!$d && ($missed === null || rsBelowAny($rel, $known)))) {
            continue;
        }
        $folder = ($s['mode'] & 0170000) === 0040000;
        if (!$d) {
            $gone[] = $folder ? "$rel/" : $rel;
            $known[$rel] = true;                // what is in it, with it
        } elseif (!rsFillSame((string) $src, $path)) {
            if ($halves !== null && !$folder && $d['ctime'] >= $halves - 2 && $d['mtime'] === $s['mtime'] && rsFillPart($j, $path, (string) $src, true)
                && rsFillStill($path, $d) && @unlink($path)) {
                continue;
            }
            $folder ? $dirs[] = $rel : $kept[] = $rel;
            $known[$rel] = true;
        } elseif ($missed !== null && $what[0] === 'h' && $of !== '' && rsFillSame((string) $src, "$dest/$of")) {
            rsFillLink($j, "$dest/$of", $path);
        }
    }
    return in_array($exit, [0, 23, 24], true) && empty($GLOBALS['rsStop']) ? ['kept' => $kept, 'dirs' => $dirs, 'gone' => $gone] : null;
}

/** Is it still the file this lstat() saw? */
function rsFillStill(string $path, array $was): bool
{
    clearstatcache();
    $now = @lstat($path);
    return $now && [$now['ino'], $now['ctime'], $now['size']] === [$was['ino'], $was['ctime'], $was['size']];
}

/** Two names the source has for one file, two files here (the copy broke off between them): one again, when they hold the same */
function rsFillLink(array &$j, string $one, string $two): void
{
    $a = @lstat($one);
    $b = @lstat($two);
    $tmp = dirname($two) . '/.uso-link-' . bin2hex(random_bytes(6));
    if ($a && $b && $a['dev'] === $b['dev'] && $a['ino'] !== $b['ino'] && $a['size'] === $b['size'] && rsFillPart($j, $two, $one, false) && @link($one, $tmp)) {
        if (!rsFillStill($two, $b) || !@rename($tmp, $two)) {
            @unlink($tmp);
        }
    }
}
