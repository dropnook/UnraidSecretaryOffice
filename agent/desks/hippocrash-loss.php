<?php
declare(strict_types=1);

/*
 * «What do I lose if … fails today?» — pure rules on what hippocrash-look.php read. For every disk, parity disk and pool:
 *
 *   one      what goes when this disk — for a pool: one of its disks — fails today: none | all (what lies on it) | gone (already) | held (it failed: its
 *            files are there only because parity computes them; `last`: one failure more and they are gone) | unknown.
 *            Reserve is what is left, never how it was built (waParity(), waPoolRedundancy()); not known is `unknown`, never a protection
 *            NOR IS A RESERVE THAT NEEDS A SICK DISK: whatever makes up for a failed disk reads the others whole. With as many disks showing faults as
 *            there is reserve, it is `unknown` (hippoFaults(), hippoPoolFaults())
 *   why      the reason, a code (lang loss.why.*) · n: how many more a pool bears · with: disks whose files go with it (parity carries them), or those with faults
 *   rebuild  yes | no | unknown: can Unraid make it again from the rest — only with every other disk readable
 *   shares   what lies there, share by share: «at least», never «exactly» — from the last look at the folders while the disk was awake (`at`),
 *            null: never looked. For a pool: what goes when the whole pool fails
 *   score    for «worst case first»
 *
 * A share's `saved` (hippoSaved()) is what Mr. Backupsy's runs really made (backupProtectionInfo()), and only a copy that doesn't die with the
 * disk: offsite | partner | usb — and `less`: folders that copy doesn't hold; such a share is not saved whole. `server`: a copy on this server, where isn't looked at · `snapshot`: only local snapshots, on the same pool or
 * disk — they die with it · none · unset: no backup set up at Mr. Backupsy's, or he was let go (hippoSavedAll()): nothing is known,
 * and nothing is said — whoever backs up in another way isn't told that there is none.
 */

const HIPPO_SAVED = ['offsite', 'partner', 'usb'];         // what counts
const HIPPO_SAVED_ORDER = ['none', 'unset', 'snapshot', 'server', 'usb', 'partner', 'offsite'];     // worst first
const HIPPO_LESS = 6;                                      // folders named that aren't in a share's backup

/** The patients, each with its loss. $f: hippoLoss()'s */
function hippoLosses(array $patients, array $f): array
{
    $f['faults'] = $f['ready'] ? hippoFaults($f) : [];
    return array_map(fn (array $p): array => ['loss' => hippoLoss($p, $f)] + $p, $patients);
}

/**
 * The loss of one patient. $f as hippoPatients() takes it, faults (hippoFaults()), besides: map: place => {t, shares}|null · saved: share => hippoSaved() ·
 * kept: pool => {t, tolerates, plan, devices}: how a sleeping pool stood when last looked at
 */
function hippoLoss(array $p, array $f): array
{
    $l = ['one' => 'unknown', 'why' => 'unseen', 'rebuild' => 'unknown'];
    $sits = array_column($p['cases'], 'sit');
    $par = $f['parity'];
    $sick = array_values(array_diff($f['faults'] ?? [], [$p['name']]));
    // its table, its signature or its header isn't as it should be: parity gives that back as it is, and a pool can't count on that disk
    $filed = array_values(array_unique(array_map(fn (array $c): string => (string) ($c['p']['name'] ?? ''), array_filter($p['cases'], fn (array $c): bool => $c['level'] === 'bad' && in_array($c['sit'], HIPPO_FILE_CASES, true)))));
    if (!$f['ready']) {
        $l['why'] = 'phase';
    } elseif ($p['kind'] === 'parity') {
        $l = in_array('parity_gone', $sits, true) ? ['one' => 'none', 'why' => 'parity_off_self', 'rebuild' => 'unknown'] : hippoLossParity($p, $par);
        $l = hippoParitySick($l, $sick, $f);
    } elseif (array_intersect($sits, ['lost', 'lost_place', 'emulated', 'unsure', 'retyped', 'locked'])) {
        $l['why'] = 'unmounted';
    } elseif ($p['kind'] === 'data') {
        $l = hippoLossSick(hippoLossData($p, $par, $f['building'], hippoStrange($f['disks'], $f['building'])), $sick, array_diff($sick, $f['away'] ?? []) ? 'doubt' : 'doubt_gone');
        // gone from the server though Unraid hasn't noticed: it isn't what could fail one day, and nothing is promised of it
        if (in_array('away', $sits, true) && $l['one'] === 'none') {
            $l = ['one' => 'unknown', 'why' => 'away', 'rebuild' => 'unknown'];
        }
        $l = $filed && in_array($l['one'], ['none', 'held'], true) ? ['one' => 'unknown', 'why' => 'filed', 'rebuild' => 'unknown', 'with' => $filed, 'n' => count($filed)] : $l;
    } else {
        $l = hippoLossPool($p, $f['pools'][$p['name']] ?? null, $f['kept'][$p['name']] ?? null, $sits, $f['disks'][$p['name']] ?? []);
        [$sick, $files] = hippoPoolFaults($p);
        $l = $files && $l['one'] === 'none' ? ['one' => 'unknown', 'why' => 'damaged', 'rebuild' => 'unknown'] : hippoLossSick($l, array_values(array_unique([...$sick, ...$filed])), 'doubt_pool');
    }
    $map = $p['kind'] === 'parity' ? null : ($f['map'][$p['name']] ?? null);
    if ($p['kind'] !== 'parity') {
        $l['at'] = $map['t'] ?? null;
        $l['shares'] = $map === null ? null : hippoShares($map['shares'], $f['saved']);
    }
    $l['score'] = hippoScore($l);
    return $l;
}

/**
 * A parity disk holds no file — but it may be what the files of a sick data disk would have to come from: with no reserve left for those after it, that isn't known.
 * $sick: the other disks with faults; a sick parity disk is none to count on either
 */
function hippoParitySick(array $l, array $sick, array $f): array
{
    if (!$sick || $l['one'] !== 'none' || !in_array($l['why'], ['parity_self', 'parity_spare'], true)) {
        return $l;
    }
    $data = array_values(array_filter($sick, fn (string $n): bool => ($f['disks'][$n]['type'] ?? '') === 'Data'));
    $left = (int) ($l['n'] ?? 0) - (count($sick) - count($data));
    return $data && $left < count($data) ? ['one' => 'unknown', 'why' => array_diff($data, $f['away'] ?? []) ? 'doubt' : 'doubt_gone', 'rebuild' => 'unknown', 'with' => $data, 'n' => count($data)]
        : ['rebuild' => 'unknown'] + $l;
}

/** A loss that counts on a reserve (n: how much of it is left): not known when as many disks it needs show faults themselves */
function hippoLossSick(array $l, array $sick, string $why): array
{
    $left = $l['one'] === 'none' ? (int) ($l['n'] ?? 0) - 1 : (int) ($l['n'] ?? 0);       // one of it makes up for the disk in question; a `held` one has used its own up
    if (!$sick || !in_array($l['why'], ['parity', 'reserve', 'emulated', 'rebuilding'], true) || $left >= count($sick)) {
        return $l;
    }
    return ['one' => 'unknown', 'why' => $why, 'rebuild' => 'unknown', 'with' => $sick, 'n' => count($sick)] + array_intersect_key($l, ['kept' => 1]);
}

/**
 * A pool's disks that work and show a fault (btrfs' and ZFS' counters, Unraid's, SMART), or are gone, and whether ZFS knows of damaged files
 *
 * @return array{0: list<string>, 1: bool}
 */
function hippoPoolFaults(array $p): array
{
    $names = [];
    $files = false;
    foreach ($p['cases'] as $c) {
        $what = $c['sit'] === 'unknown' ? ($c['p']['what'] ?? '') : '';
        $files = $files || $what === 'zfs_files';
        $names = [...$names, ...(in_array($c['sit'], ['errors', 'checksums', 'reads', 'wear', 'away'], true) ? [(string) ($c['p']['name'] ?? '')] : []), ...($what === 'zfs_devs' ? (array) ($c['p']['needed'] ?? []) : [])];
    }
    return [array_values(array_unique(array_filter($names, fn ($n): bool => is_string($n) && $n !== ''))), $files];
}

/** Does a copy elsewhere hold the share whole */
function hippoWhole(array $s): bool
{
    return in_array($s['kind'], HIPPO_SAVED, true) && empty($s['less']);
}

/** The shares with how each is saved, the unsaved ones first, then those saved only in part */
function hippoShares(array $names, array $saved): array
{
    $order = array_flip(HIPPO_SAVED_ORDER);
    $at = array_map(fn (array $s): int => ($order[$s['kind']] ?? 0) + (hippoWhole($s) ? 10 : 0), array_map(fn (string $s): array => $saved[$s] ?? ['kind' => 'unset'], array_combine($names, $names)));
    $out = array_map(fn (string $s): array => ['name' => $s] + ($saved[$s] ?? ['kind' => 'unset']), $names);
    usort($out, fn (array $a, array $b): int => $at[$a['name']] <=> $at[$b['name']] ?: strnatcasecmp($a['name'], $b['name']));
    return $out;
}

/** A parity disk: no files on it — but it may be what an emulated disk is computed from */
function hippoLossParity(array $p, array $par): array
{
    if (in_array($p['name'], $par['off'], true)) {
        return ['one' => 'none', 'why' => 'parity_off_self', 'rebuild' => 'unknown'];           // it protects nothing right now
    }
    $after = $par['works'] - 1 - count($par['emulated']);
    return match (true) {
        $after < 0 && $par['emulated'] => ['one' => 'all', 'why' => 'parity_carries', 'rebuild' => 'no', 'with' => $par['emulated']],
        $after > 0                     => ['one' => 'none', 'why' => 'parity_spare', 'rebuild' => 'yes', 'n' => $after],
        default                        => ['one' => 'none', 'why' => 'parity_self', 'rebuild' => 'yes'],
    };
}

/** The array's data disks in a state that says nothing about parity (neither well nor computed from it), by name */
function hippoStrange(array $disks, array $building): array
{
    return array_values(array_map(fn (array $d): string => (string) ($d['name'] ?? ''), array_filter($disks, fn (array $d): bool => ($d['type'] ?? '') === 'Data' && diskstateAssigned($d)
        && !in_array($d['status'] ?? '', ['DISK_OK', ...DISKSTATE_EMULATED], true) && !isset($building[$d['name'] ?? '']))));
}

/** An array disk: what parity can still carry. $strange: disks in a state nobody knows */
function hippoLossData(array $p, array $par, array $building, array $strange = []): array
{
    $what = $building[$p['name']]['what'] ?? null;
    if ($what === 'clear') {
        return ['one' => 'none', 'why' => 'clear', 'rebuild' => 'unknown'];
    }
    if ($strange) {
        return ['one' => 'unknown', 'why' => 'strange', 'rebuild' => 'unknown', 'with' => $strange];       // what parity still carries then, nobody knows
    }
    if (in_array($p['name'], $par['emulated'], true)) {
        // it failed already: its files are computed from the others as long as parity carries every such disk
        // … and with no reserve left (`last`) one failure more takes them
        return $par['works'] >= count($par['emulated']) ? ['one' => 'held', 'why' => $what === 'rebuild' ? 'rebuilding' : 'emulated', 'rebuild' => 'yes', 'last' => $par['left'] === 0, 'n' => $par['left']] : ['one' => 'unknown', 'why' => 'too_many', 'rebuild' => 'unknown'];
    }
    return match (true) {
        $par['left'] === null => ['one' => 'all', 'why' => 'no_parity', 'rebuild' => 'no'],
        $par['left'] > 0      => ['one' => 'none', 'why' => 'parity', 'rebuild' => 'yes', 'n' => $par['left']],
        $par['works'] > 0     => ['one' => 'all', 'why' => 'parity_used', 'rebuild' => 'no', 'with' => $par['emulated']],
        default               => ['one' => 'all', 'why' => array_filter($par['off'], fn (string $n): bool => isset($building[$n])) ? 'parity_building' : 'parity_off', 'rebuild' => 'no'],
    };
}

/** A pool: what one of its disks more would cost. $row: waPoolRedundancy()'s, $kept: from the last look while it was awake */
function hippoLossPool(array $p, ?array $row, ?array $kept, array $sits, array $d): array
{
    $known = $row !== null && empty($row['unread']);
    return match (true) {
        in_array('split', $sits, true)          => ['one' => 'unknown', 'why' => 'split', 'rebuild' => 'unknown'],
        in_array('gone', $sits, true) || ($known && $row['lost']) => ['one' => 'gone', 'why' => 'stands', 'rebuild' => 'unknown'],
        ($d['fsStatus'] ?? '') !== 'Mounted'    => ['one' => 'unknown', 'why' => 'unmounted', 'rebuild' => 'unknown'],
        $known                                  => hippoLossRow($row),
        $kept !== null && $p['asleep']          => hippoLossRow($kept) + ['kept' => $kept['t']],
        $row !== null                           => ['one' => 'unknown', 'why' => $p['asleep'] ? 'asleep' : 'unread', 'rebuild' => 'unknown'],
        // neither ZFS nor btrfs: a file system of one disk
        in_array(diskstatePlain($p['fs']), ['xfs', 'reiserfs', 'ext4', 'exfat', 'ntfs'], true) => ['one' => 'all', 'why' => 'single', 'rebuild' => 'no'],
        default                                 => ['one' => 'unknown', 'why' => 'unread', 'rebuild' => 'unknown'],
    };
}

/** One row of waPoolRedundancy(), or what was kept of it */
function hippoLossRow(array $r): array
{
    $n = $r['tolerates'];
    return match (true) {
        $n === null => ['one' => 'unknown', 'why' => !empty($r['filling']) ? 'filling' : 'behind', 'rebuild' => 'unknown'],
        $n > 0      => ['one' => 'none', 'why' => 'reserve', 'rebuild' => 'yes', 'n' => $n],
        default     => ['one' => 'all', 'why' => ($r['plan'] ?? 0) > 0 ? 'reserve_used' : ($r['devices'] > 1 ? 'stripe' : 'single'), 'rebuild' => 'no'],
    };
}

/** Worst case first: what is gone, what one failure takes (first where shares have no copy elsewhere), what hangs on parity, what isn't known, what costs nothing */
function hippoScore(array $l): float
{
    // a share without any copy weighs, one saved in part tips the scales between two alike
    $part = count(array_filter($l['shares'] ?? [], fn (array $s): bool => in_array($s['kind'] ?? 'none', HIPPO_SAVED, true) && !hippoWhole($s)));
    $none = count(array_filter($l['shares'] ?? [], fn (array $s): bool => !in_array($s['kind'] ?? 'none', HIPPO_SAVED, true)));
    $bare = min(99, $none) + min(99, $part) / 100;
    return match ($l['one']) {
        'gone'    => 400 + $bare,
        'all'     => ($l['shares'] ?? null) === [] && empty($l['with']) ? 150 : 300 + $bare,
        'held'    => (!empty($l['last']) ? 260 : 100) + $bare / 100,
        'unknown' => 200 + $bare,
        default   => $bare > 0 ? 10 + $bare / 100 : 0,
    };
}

// ===================================================================== how a share is saved

/**
 * One share: what backupProtectionInfo() says of it, as the question here needs it. at: when the newest good copy that counts was made ·
 * names: the partners · less: folders in it that aren't in that copy — at a partner the datasets that stayed here (`lacks`, by what the engine sent: the
 * same as on every desk) · note, level: for the office's label (Office.backupChip())
 */
function hippoSaved(string $share, array $info, ?array $truth, array $less = []): array
{
    $good = fn (string $level): int => max([0, ...array_map(fn (array $t): int => (int) ($t['good'][$share] ?? 0), array_values(array_filter((array) ($truth['targets'] ?? []), fn ($t) => is_array($t) && ($t['level'] ?? '') === $level)))]);
    $main = backupMainProtLevel((array) ($truth['kopia'] ?? []));
    $time = fn (string $level): int => max($good($level), $main === $level ? (int) ($truth['kopia']['good'][$share] ?? 0) : 0);
    $partner = 0;
    foreach ((array) ($truth['partner'] ?? []) as $units) {
        $u = $units["share:$share"] ?? null;
        $partner = max($partner, !empty($u['ok']) ? (int) ($u['time'] ?? 0) : 0);
    }
    [$kind, $at] = match (true) {
        $info['level'] === null      => ['unset', 0],
        in_array($info['level'], ['offsite', 'usb'], true) => [$info['level'], $time($info['level'])],
        (bool) $info['partners']     => ['partner', $partner],
        $info['level'] === 'local'   => [$time('local') > 0 ? 'server' : 'snapshot', $time('local')],
        default                      => ['none', 0],
    };
    $note = backupProtectionNote($info);
    $names = $info['partners'];
    if ($kind === 'partner') {
        $lacks = array_column($info['lacks'] ?? [], 'list', 'name');
        $whole = array_values(array_diff($names, array_keys($lacks)));
        // one of them has all of it: he counts alone
        [$names, $left] = $whole ? [$whole, []] : [$names, array_values(array_unique(array_merge(...array_values($lacks))))];
        $less = array_values(array_unique([...$left, ...$less]));
    }
    return ['kind' => $kind] + ($at > 0 ? ['at' => $at] : []) + ($kind === 'partner' ? ['names' => array_slice($names, 0, 5)] : [])
        + ($less && in_array($kind, HIPPO_SAVED, true) ? ['less' => array_slice($less, 0, HIPPO_LESS), 'less_n' => count($less)] : [])
        + ['level' => $info['level']] + ($note !== null ? ['note' => $note] : []);
}

/**
 * The folders of a share that its copy elsewhere doesn't hold, though the share as a whole counts as saved: those the user's rules leave out
 * (kopia_ignore, plain folders only), and in a share of apps or VMs those that go nowhere yet ($tops: its folders as last seen)
 *
 * @return list<string>
 */
function hippoLess(string $share, array $info, array $tops, array $settings, ?array $truth, array $appShares): array
{
    $rank = ['none' => 0, 'local' => 1, 'usb' => 2, 'offsite' => 3];
    $is = $rank[$info['level'] ?? ''] ?? 0;
    if ($is < 2) {
        return [];
    }
    $out = [];
    $rules = array_filter((array) ($settings["share|$share"]['kopia_ignore'] ?? []), fn ($r) => trim((string) $r) !== '');
    foreach ($rules ?: (array) ($settings['kopia']['ignore'] ?? []) as $rule) {        // the general ones for a share without rules of its own
        $r = trim((string) $rule, '/');
        if (str_starts_with((string) $rule, '/') && $r !== '' && !preg_match('/[*?\[]/', $r)) {
            $out[] = $r;
        }
    }
    foreach ($tops as $top) {
        if (($rank[backupProtectionInfo("/mnt/user/$share/$top", $settings, $appShares, $truth)['level'] ?? ''] ?? 0) < $is) {
            $out[] = $top;
        }
    }
    return array_values(array_unique($out));
}
