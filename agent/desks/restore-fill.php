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
 *   - rsync's exit 23 from a backup target (`target` in a copy step, set by whoever plans a copy from one): the copy
 *     ended, and the files it could not read are named (rsMissed()); never from anything else
 */

const RS_FILL_SYNC   = 120.0;       // s: how often a fill has what it wrote brought onto the disks (its checkpoint)
const RS_MISSED_SHOW = 50;          // names kept in the journal for the page; all of them in the restore's folder
const RS_MISSED_MAX  = 4000;        // more than that isn't «a few files missing»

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
 * lines that name only an attribute (a «.» first) left out. $exit: rsync's; $said: where its errors begin in the log.
 *
 * @param-out int $exit
 * @param-out int $said
 * @return Generator<int, array{0: string, 1: string}>
 */
function rsLook(array &$j, array $opts, array $args, ?int &$exit, ?int &$said): Generator
{
    $log = rsDir($j['id']) . '/log.txt';
    $out = rsDir($j['id']) . '/look.txt';
    clearstatcache(true, $log);
    $said = (int) @filesize($log);
    $exit = rsIntoFile($j, array_merge(['rsync', '-n', '-aHX', '--sparse', '--numeric-ids', '--no-inc-recursive', '--out-format=%i %n'], $opts, $args), $out);
    return (function () use (&$j, $out): Generator {
        $h = @fopen($out, 'r');
        for ($n = 1; $h && ($l = fgets($h)) !== false; $n++) {
            if ($n % 500 === 0) {
                rsBeat($j);                 // a long list looked at on slow disks: the heartbeat goes on
            }
            if (preg_match('/^([<>ch][fdLDS][^ ]{9}) (.+)$/sD', rtrim($l, "\n"), $m)) {
                yield [$m[1], rtrim(rsUnescape($m[2]), '/')];
            } elseif (preg_match('/^cannot delete non-empty directory: (.+)$/sD', rtrim($l, "\n"), $m)) {
                yield ['*folder', rsUnescape($m[1])];                  // a folder with something in it where a file should go: not itemized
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
 * (a disk pulled out reads like one bad file after the other); a half file is taken away; and the same copy as a dry run
 * must find nothing else left to do, but another name (a hard link) of a file that is missing.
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
        if ($is && ($is['mode'] & 0170000) === 0100000 && (!$st || $is['size'] !== $st['size'] || $is['mtime'] !== $st['mtime'])) {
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
    foreach ($left as [, $rel]) {
        if (isset($r['files'][$rel]) || rsBelowAny($rel, $r['dirs'])) {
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

/** The end of a copy with files missing: a warning that names them, the first ones in the journal, all in the restore's folder */
function rsMissedResult(array &$j, int $i, array $missed): array
{
    writeAtomic(rsDir($j['id']) . "/missed-$i", implode("\0", $missed), 0600, 0, 0);
    $show = rsNamesShown($missed);
    foreach (array_slice($show, 0, RS_MISSED_MAX) as $n) {
        rsLog($j['id'], "  not copied, it can't be read: $n");
    }
    $j['steps'][$i]['missed'] = array_slice($show, 0, RS_MISSED_SHOW);
    return ['state' => 'warning', 'note' => 'copy_missed', 'params' => ['n' => count($missed), 'names' => rsNamesSome($show)]];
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
    $plan = rsFillRoom($plan, $share, $need, $ctx);
    return rsFillSteps($plan, $step, $places, $owner, [], $ctx);
}

/** The room for a fill, said before anything is copied: where Unraid puts it, and on the array that a file needs one disk */
function rsFillRoom(array $plan, string $share, array $need, array &$ctx): array
{
    $space = rsShareSpace($share, $ctx);
    $plan['sizes'] = $need + ['free' => $space['free'], 'what' => 'files'];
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
    if ($all) {
        $steps[] = ['do' => 'start', 'containers' => $all, 'only_stopped' => true] + ($left ? ['also' => $left] : []);
        $plan['putback_pre'] = [['do' => 'stop', 'containers' => $all]];
        $plan['putback_post'] = [['do' => 'start', 'containers' => $all, 'only_stopped' => true]];
    }
    $plan['after'][] = ['key' => 'after.files_place', 'params' => ['path' => $step['to']]];
    $config = fn (array $n): bool => rsFillHolds($step['sources'], (string) ($n['config'] ?? ''), $share);
    foreach (!empty($plan['moment']['ours']) || !empty($plan['moment']['kopia']) ? rsNcBack((array) ($owner['nextcloud'] ?? []), ["/mnt/user/$share"]) : [] as $n) {
        if ($config($n)) {
            $who = ['container' => (string) $n['container'], 'occ' => (string) $n['occ'], 'user' => (string) $n['user']];
            $steps[] = ['do' => 'maintenance_off'] + $who;
            $plan['after'][] = ['key' => 'after.nextcloud_maintenance', 'params' => $who];
        }
    }
    $plan['steps'] = $steps;
    return $plan;
}

/** Does the moment hold this folder of the share (a Nextcloud's config), in any of its parts? */
function rsFillHolds(array $sources, string $path, string $share): bool
{
    $hit = false;
    foreach (str_starts_with($path, "/mnt/user/$share/") ? $sources : [] as $s) {
        $real = rsSnapReal($s . substr($path, strlen("/mnt/user/$share")));
        $hit = $hit || ($real !== null && rsThere($real));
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

/** Is an rsync still writing into this folder (its job was killed, it wasn't)? */
function rsFillWriter(string $to): bool
{
    $args = ["$to/", officeUnraidPath($to) . '/'];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
        $a = explode("\0", rtrim((string) @file_get_contents($f), "\0"));
        if (basename($a[0]) === 'rsync' && array_intersect($args, $a)) {
            return true;
        }
    }
    return false;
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
    // the very same source: that snapshot (never another one of the name), or the folder brought back elsewhere
    foreach ((array) $step['sources'] as $s) {
        $real = rsSnapReal((string) $s, 'plan');
        if ($real === null || !is_dir($real)) {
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
    if (rsFillWriter((string) $step['to'])) {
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
    $left = rsLeftStopped($j);
    $step['continue'] = ['left' => $left] + $begun;
    $owner = rsFillOwner((string) ($j['target']['path'] ?? "/mnt/user/$share")) ?? ['kind' => 'share', 'name' => $share, 'id' => $share, 'vm_state' => null];
    return rsFillSteps($plan, $step, rsLocate("/mnt/user/$share", $ctx), $owner, $left, $ctx);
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

/**
 * The fill's copy step. The first time the share must be empty, and no file that appears meanwhile is written over
 * (--ignore-existing). Continued (`continue`: the `begun` of the copy that broke off), in this order: its rsync's own half
 * files go; after another boot everything written since the last checkpoint is read and compared, not believed by size and
 * time (with --sparse a file a power cut emptied has both right); what someone changed since is left alone and named; then
 * rsync goes on. rsync puts a file into its place only once it is whole, so a file that is there counts.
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
    if ($was !== null && rsFillWriter($to)) {
        return rsFail('copy_failed', ['path' => $to], 'an rsync still writes there');
    }

    // what a restore that goes on with this one needs, on the disk before the first file
    $st = (array) @stat($dest);
    $boot = rsBootId();
    $b = ['since' => (int) ($was['since'] ?? time()), 'check' => (int) ($was['check'] ?? time()), 'boot' => $boot, 'done' => (int) ($was['done'] ?? 0),
          'doubt' => $was !== null && (!empty($was['doubt']) || ($was['boot'] ?? '') !== $boot),
          'root' => $was['root'] ?? [$st['mode'] & 07777, $st['uid'], $st['gid']]];
    $j['steps'][$i]['begun'] = $b;
    $j['steps'][$i]['undo'] = $undo = rsWithinUndo(array_map(fn ($n) => ['do' => 'aside', 'path' => "$to/$n", 'to' => rsBeside("$to/$n", 'putback-{T}'), 'optional' => true], (array) ($s['names'] ?? [])), $s);
    rsJournalWrite($j);
    run(['sync', rsDir($j['id']) . '/journal.json', rsDir($j['id'])], 120);

    $foreign = !empty($s['foreign']) || array_filter($from, fn ($x) => rsForeignPath($x));
    $opts = array_merge($foreign ? ['--no-D', '--chmod=ug-s'] : [], array_map(fn ($n) => '--exclude=' . rsPattern((string) $n), (array) ($s['exclude'] ?? [])));
    $args = array_merge(array_map(fn ($x) => "$x/", $from), ["$dest/"]);
    $acl = rsAclArgs($dest);
    $total = (int) ($j['sizes']['need'] ?? 0) ?: null;
    $target = !empty($s['target']);
    $kept = [];
    $tick = rsFillTick($j, $i, $dest, $was !== null);
    try {
        if ($was !== null) {
            rsFillTemps($j, $from, $dest, $b['since']);
            if ($b['doubt'] && !rsFillAgain($j, $i, $from, $dest, $b['check'], $acl, $opts, $target, $tick)) {
                return rsFail('copy_failed', ['path' => $to], empty($GLOBALS['rsStop']) ? 'what was written last could not be compared' : 'stopped') + ['undo' => $undo];
            }
            $j['steps'][$i]['begun']['doubt'] = false;
            rsJournalWrite($j);
            $kept = rsFillTheirs($j, array_merge($acl, $opts), $from, $dest);
            if ($kept === null) {
                return rsFail('copy_failed', ['path' => $to], empty($GLOBALS['rsStop']) ? 'what is there could not be compared' : 'stopped') + ['undo' => $undo];
            }
            if ($kept) {
                $list = rsDir($j['id']) . "/kept-$i";
                writeAtomic($list, implode("\0", array_map('rsPattern', $kept)) . "\0", 0600, 0, 0);
                array_push($opts, '--from0', "--exclude-from=$list");
            }
        } else {
            $opts[] = '--ignore-existing';
        }
        [$exit, $said, $acl] = rsRsync($j, $i, $acl, $opts, $args, $total, $tick);
        $missed = $exit === 23 && $target ? rsMissed($j, $i, array_merge($acl, $opts), $from, $dest, $said) : null;
        if ($exit !== 0 && $exit !== 24 && $missed === null) {
            return rsFail('copy_failed', ['path' => $to, 'exit' => $exit], 'rsync exit ' . $exit) + ['undo' => $undo];
        }
        // whole: and on the disks before it is called so
        $out = rsDir($j['id']) . '/look.txt';
        if (rsIntoFile($j, array_merge(['sync', '-f'], array_filter((array) $s['places'], 'is_dir') ?: [$dest]), $out) !== 0) {
            return rsFail('copy_failed', ['path' => $to], 'sync') + ['undo' => $undo];
        }
        @unlink($out);
    } finally {
        rsFillRoot($dest, $b['root']);
    }
    if ($kept) {
        $j['steps'][$i]['kept'] = array_slice(rsNamesShown($kept), 0, RS_MISSED_SHOW);
    }
    if ($missed !== null) {
        return rsMissedResult($j, $i, $missed) + ['undo' => $undo];
    }
    if ($kept) {
        return ['state' => 'warning', 'note' => 'copy_kept', 'params' => ['n' => count($kept), 'names' => rsNamesSome(rsNamesShown($kept))], 'undo' => $undo];
    }
    $gaps = rsSubvolGaps($from);
    if ($gaps === null || $gaps) {
        return ['state' => 'warning', 'note' => $gaps === null ? 'copy_gaps_unknown' : 'copy_gaps', 'params' => ['names' => rsNamesSome((array) $gaps)], 'undo' => $undo];
    }
    return $exit === 24 ? ['state' => 'warning', 'note' => 'copy_vanished', 'undo' => $undo] : ['state' => 'ok', 'undo' => $undo];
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
 * that failed notes nothing.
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
            $b['check'] = $st['exitcode'] === 0 ? min($at, time()) : $b['check'];
            proc_close($sync);
            $sync = null;
        }
        if ($sync === null && $now - $last >= $every) {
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

/**
 * The half files a killed rsync left: .<name>.XXXXXX beside where <name> goes, written since the copy began, still root's
 * alone as rsync makes them — and only where the moment has that <name>, and not a file called so itself.
 */
function rsFillTemps(array &$j, array $from, string $dest, int $since): void
{
    foreach (rsFillFind($j, $dest, ['-user', '0', '-name', '.*.??????', '-newerct', '@' . ($since - 2)]) ?? [] as $rel) {
        $st = @lstat("$dest/$rel");
        if (!$st || ($st['mode'] & 077) !== 0 || !preg_match('/^(\..+)\.[A-Za-z0-9]{6}$/sD', basename($rel), $m) || rsFromWhich($from, $rel) !== null) {
            continue;
        }
        $in = dirname($rel) === '.' ? '' : dirname($rel) . '/';
        $of = rsFromWhich($from, $in . substr($m[1], 1)) ?? rsFromWhich($from, $in . $m[1]);       // .x.XXXXXX is x's, or .x's
        foreach ($of === null && strlen(basename($rel)) > 240 ? $from : [] as $s) {
            foreach (@scandir(rtrim("$s/$in", '/')) ?: [] as $n) {                                  // a long name is cut for it
                $of ??= str_starts_with($n, substr($m[1], 1)) || str_starts_with($n, $m[1]) ? "$s/$in$n" : null;
            }
        }
        if ($of !== null && @unlink("$dest/$rel")) {
            rsLog($j['id'], '  half file of the copy before taken away: ' . rsNameShown($rel));
        }
    }
}

/**
 * After another boot: what was written since the last checkpoint is read whole on both sides and copied again where it
 * differs. One that can't be read at the source (a target's bad sector) is taken away here: the copy names it then.
 */
function rsFillAgain(array &$j, int $i, array $from, string $dest, int $check, array $acl, array $opts, bool $target, callable $tick): bool
{
    $lists = [];
    $found = rsFillFind($j, $dest, ['-newerct', '@' . ($check - 2)]);
    foreach ($found ?? [] as $rel) {
        $d = @lstat("$dest/$rel");
        foreach ($from as $k => $src) {
            $s = @lstat("$src/$rel");
            if ($s !== false) {
                if ($d && ($s['mode'] & 0170000) === 0100000 && $s['size'] === $d['size'] && $s['mtime'] === $d['mtime']) {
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
        foreach (array_keys($r['files'] ?? []) as $rel) {
            @unlink("$dest/$rel");
        }
        if ($exit !== 0 && $r === null) {
            return false;
        }
    }
    return $found !== null;
}

/**
 * What lies in the share and isn't what the copy wrote: changed since (another time), or something else of that name. Left
 * as it is. The same time but another size is half a file of the copy's (a power cut) and no one's work: copied again.
 * Null when it could not be looked at.
 *
 * @return list<string>|null
 */
function rsFillTheirs(array &$j, array $opts, array $from, string $dest): ?array
{
    $out = [];
    $left = rsLook($j, $opts, array_merge(array_map(fn ($x) => "$x/", $from), ["$dest/"]), $exit, $said);
    clearstatcache();
    foreach ($left as [, $rel]) {
        $d = @lstat("$dest/$rel");
        $src = $d ? rsFromWhich($from, $rel) : null;
        $s = $src !== null ? @lstat($src) : false;
        if (!$s) {
            continue;
        }
        $type = $s['mode'] & 0170000;
        if ($type !== ($d['mode'] & 0170000)) {
            $out[] = $rel;
        } elseif ($type === 0100000) {
            // a time the share's file system can't hold (before 1901, after 2038 on an older XFS) says nothing
            if ($s['mtime'] !== $d['mtime'] && $s['mtime'] > -2147483648 && $s['mtime'] < 2147483647) {
                $out[] = $rel;
            }
        } elseif ($type === 0120000) {
            if (@readlink($src) !== @readlink("$dest/$rel")) {
                $out[] = $rel;
            }
        } elseif ($type !== 0040000) {
            $out[] = $rel;
        }
    }
    sort($out, SORT_STRING);
    return in_array($exit, [0, 23, 24], true) && empty($GLOBALS['rsStop']) ? $out : null;
}
