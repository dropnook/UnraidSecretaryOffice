<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini's lanes (round 2 of her page's concept, 2026-12-12): whose a snapshot is, and what she does to it.
 * ONE table, here — the page reads it from her state (`src` on every snapshot), every action asks it again against a
 * fresh scan, so a refusal holds for a request sent straight to the agent too.
 *
 *   lane      how she knows                                                    delete            bulk  rename  hold
 *   hers      uso-plan-<plan>-… / auto-<plan>-… of a living plan               yes               yes   yes     yes
 *             (snapPlanOwns()), or made on her page (her record of what she
 *             made, snapshotMade*(): ZFS by guid AND dataset — a copy of it
 *             another tool sent elsewhere keeps the guid and is not hers —,
 *             btrfs by path + time)
 *   backup    the engine's names (uso-backup-…, unraidbackup-…, a prefix of    one at a time —   no    no      no
 *             the user's; btrfs YYYYMMDD-HHMM, only in the folders he keeps    never while his
 *             them in: <disk>/.btrfs-snap and his btrfs_snap_dir, as the       lock is held;
 *             Night Watchman reads them), and every ZFS name that begins       never his newest
 *             with uso-usb- (reserved for his USB targets' own snapshots,      (by creation time,
 *             2.0.0), on a USB disk's pool too: Mr. Backupsy's. She never      as his retention
 *             gives such a name herself (create, rename: engine_name)          counts) on that
 *                                                                              dataset or folder
 *                                                                              while he is hired
 *                                                                              and it is not
 *                                                                              switched off in
 *                                                                              his settings
 *   tool      autosnap_ (Sanoid), syncoid_ (Syncoid), zfs-auto-snap            one at a time     no    no      yes
 *   unknown   every other name — also hand-made ones from before her record    one at a time     no    no      yes
 *   partner   a partner office's copy (the door's), its pair still there       one at a time,    no    no      no
 *             (snapshotPartnerLocked()). A leftover of an ended pair goes      only with the
 *             one at a time like an unknown one.                               request's
 *                                                                              `partner_ok` (the
 *                                                                              page's tick); never
 *                                                                              the last one of its
 *                                                                              dataset, never
 *                                                                              while a transfer of
 *                                                                              that unit runs or
 *                                                                              waits to go on, or
 *                                                                              a restore ticket
 *                                                                              for the pair is open
 *
 * One of Mr. Backupsy's a partner's next transfer builds on (the last one that partner got: the engine's
 * state/partner-sent.json, read — never the partner asked) carries `shared` in her state: not in bulk like all of his,
 * and deleted only with the request's `partner_ok` (the page's note says what follows, snapshotBaseLook()).
 *   vm, docker  Unraid's list, Docker's layers: never hers (as before)
 *
 * Her plans' retention goes through snapshotDelete() like the page: what it thins is always `hers` (a plan's own names,
 * the older auto-<plan>-… too), so it passes as before.
 *
 * Several at once = a background job (atd, like every job that must outlive the agent): snapshot.bulk_delete takes her
 * own only, at most SNAPSHOT_BULK_MAX (the Night Watchman remembers WATCH_SNAP_OFFICE_N removals), writes the job
 * (data/snapshot/bulk.json, root only like her record) and hands `php agent.php job snapshot-bulk` to atd. The job
 * deletes in pieces of SNAPSHOT_BULK_CHUNK through snapshotDelete() — each `zfs destroy` after a line in her record that
 * says what is about to go ({"do": "deleting", …}: a job killed between the destroy and its «deleted» line never makes
 * the watchman report a snapshot as gone) — and ends at once when the array stops or she is let go. Its progress is in
 * the job file; her state carries the short form (`bulk`), snapshot.bulk_status answers it without a scan.
 */

const SNAPSHOT_BULK_MAX      = 1000;
const SNAPSHOT_BULK_CHUNK    = 25;        // snapshots per piece: progress and an array stop are looked at between two
const SNAPSHOT_BULK_FAILURES = 50;        // failures kept in the job file (all are counted)
const SNAPSHOT_BULK_QUEUED   = 120;       // seconds a job may wait for atd before it counts as never started
const SNAPSHOT_MADE_MAX      = 5000;      // snapshots she remembers having made (the oldest forgotten first)
const SNAPSHOT_TOOLS         = ['sanoid' => 'autosnap_', 'syncoid' => 'syncoid_', 'zas' => 'zfs-auto-snap'];
const SNAPSHOT_TOOL_NAMES    = ['sanoid' => 'Sanoid', 'syncoid' => 'Syncoid', 'zas' => 'zfs-auto-snapshot'];

// ===================================================================== whose it is

/**
 * Whose a snapshot is (the table above). $ctx: snapshotLaneCtx().
 *
 * @return array{lane: string, by: string, plan?: string}  lane: hers | backup | tool | unknown | partner | vm | docker;
 *         by: plan | made | backup | sanoid | syncoid | zas | partner | vm | docker | '' (unknown)
 */
function snapshotSource(array $s, array $ctx): array
{
    $name = (string) ($s['name'] ?? '');
    $fs = (string) ($s['fs'] ?? 'zfs');
    if (!empty($s['docker'])) {
        return ['lane' => 'docker', 'by' => 'docker'];
    }
    if ($fs === 'vm') {
        return ['lane' => 'vm', 'by' => 'vm'];
    }
    if (is_array($s['partner'] ?? null)) {
        return ['lane' => 'partner', 'by' => 'partner'];     // its uso-backup-… names are the partner's engine's, not ours
    }
    // the engine's first: what matches its names is never a plan's, whatever it looks like (snapPlanDoomed() says the same)
    if (snapshotEngineMade($s, $ctx)) {
        return ['lane' => 'backup', 'by' => 'backup'];
    }
    foreach ((array) ($ctx['plans'] ?? []) as $p) {
        if (is_array($p) && is_string($p['id'] ?? null) && snapPlanOwns($p, $name)) {
            return ['lane' => 'hers', 'by' => 'plan', 'plan' => $p['id']];
        }
    }
    // ZFS: the guid AND the dataset it was made on — a copy another tool sent elsewhere (zfs send, Syncoid) keeps the guid
    $made = $ctx['made']['zfs'][(string) ($s['guid'] ?? '')] ?? null;
    if ($fs === 'zfs' ? (is_array($made) && is_string($made['ds'] ?? null) && $made['ds'] !== '' && $made['ds'] === ($s['ds'] ?? null))
                      : (isset($ctx['made']['btrfs'][(string) ($s['path'] ?? '')]) && $ctx['made']['btrfs'][(string) $s['path']] === ($s['t'] ?? null))) {
        return ['lane' => 'hers', 'by' => 'made'];
    }
    foreach (SNAPSHOT_TOOLS as $tool => $prefix) {
        if (str_starts_with($name, $prefix)) {
            return ['lane' => 'tool', 'by' => $tool];
        }
    }
    return ['lane' => 'unknown', 'by' => ''];
}

/**
 * One of the engine's by its name — and, on btrfs, by where it lies: only a folder directly in one of his snapshot
 * folders on the disk (<disk>/.btrfs-snap or his btrfs_snap_dir — `snap_dirs`), as the Night Watchman reads them
 * (watchmanSnaps()). A folder YYYYMMDD-HHMM anywhere else is somebody else's.
 */
function snapshotEngineMade(array $s, array $ctx): bool
{
    $fs = (string) ($s['fs'] ?? 'zfs');
    // the USB targets' own snapshots (2.0.0, the reserved prefix): his on whatever pool they lie - a USB disk's too
    if ($fs === 'zfs' && str_starts_with((string) ($s['name'] ?? ''), BACKUP_SNAP_PREFIX_USB)) {
        return true;
    }
    if (!backupIsEngineSnap((string) ($s['name'] ?? ''), (array) ($ctx['prefixes'] ?? []), $fs)) {
        return false;
    }
    if ($fs !== 'btrfs') {
        return true;
    }
    $dir = dirname((string) ($s['path'] ?? ''));
    return dirname($dir) === rtrim((string) ($s['ds'] ?? ''), '/') && in_array(basename($dir), (array) ($ctx['snap_dirs'] ?? [SNAPSHOT_BTRFS_DIR]), true);
}

/** The engine's prefixes on this server and the defaults: what was ever the engine's stays his */
function snapshotEnginePrefixes(?array $settings = null): array
{
    $settings ??= array_key_exists('settings', $GLOBALS['snapshotEngine'] ?? []) ? (array) $GLOBALS['snapshotEngine']['settings'] : backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    return array_values(array_unique(array_merge(backupSnapPrefixes(backupSetting($settings, 'general', 'snap_prefix')), backupSnapPrefixes(null))));
}

/**
 * A name she never gives (create, rename): one of the engine's shape — ZFS <prefix>YYYYMMDD-HHMM, btrfs that and the bare
 * YYYYMMDD-HHMM. Such a snapshot would count as Mr. Backupsy's, and with a later time as his newest — his real newest
 * would be free to go. $fs: the filesystems the name is for.
 *
 * @param list<string> $fs
 */
function snapshotRefuseEngineName(string $name, array $fs): void
{
    $prefixes = snapshotEnginePrefixes();
    foreach ($fs as $one) {
        if (backupIsEngineSnap($name, $prefixes, $one) || str_starts_with($name, BACKUP_SNAP_PREFIX_USB)) {
            throw new Problem('engine_name', ['name' => $name, 'detail' => "$name — a name of the kind Mr. Backupsy gives his snapshots: Ms. Snapshotini doesn't give it"]);
        }
    }
}

/**
 * What the table needs to know, read once per scan or action: the engine's prefixes (its settings.ini and the defaults —
 * what was ever the engine's stays his), her plans, her record of what she made, and Mr. Backupsy: hired, what he backs
 * up (settings.ini), whether his lock is held right now, his newest snapshot per dataset / btrfs folder (by creation
 * time, as his retention counts: `zfs list -s creation` — never by the stamp in the name, which a clock set back or a
 * name given by hand would turn round). $all: the snapshots of the scan.
 * Tests: `$GLOBALS['snapshotEngine']` = [hired, settings, running].
 */
function snapshotLaneCtx(array $all): array
{
    $t = $GLOBALS['snapshotEngine'] ?? [];
    $settings = array_key_exists('settings', $t) ? (array) $t['settings'] : backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = [
        'prefixes' => snapshotEnginePrefixes($settings),
        'snap_dirs' => array_values(array_unique([SNAPSHOT_BTRFS_DIR, basename((string) backupSetting($settings, 'general', 'btrfs_snap_dir', SNAPSHOT_BTRFS_DIR))])),
        'plans'    => snapPlans(),
        'made'     => snapshotMadeRead(),
        'hired'    => array_key_exists('hired', $t) ? (bool) $t['hired'] : deskHired('backup'),
        'settings' => $settings,
        'running'  => array_key_exists('running', $t) ? (bool) $t['running'] : null,      // null: looked up when an action asks
        'newest'   => [],
        'copies'   => [],       // a partner's copies here, per dataset: how many of the engine's snapshots (others' never count), the id of the newest of them
        'partner_ok' => false,  // the request carries the page's confirmation for a partner's copy or base (snapshotDelete())
        'left'     => array_key_exists('left', $t) ? (array) $t['left'] : snapshotEngineLeft(),
    ];
    $ctx['shared'] = $ctx['hired'] ? snapshotSharedRead($settings) : [];
    foreach ($all as $s) {
        if (!is_array($s)) {
            continue;
        }
        if (snapshotSource($s, $ctx)['lane'] === 'backup') {
            $key = snapshotEngineKey($s);
            $ctx['newest'][$key] = max($ctx['newest'][$key] ?? 0, snapshotMadeAt($s));
        }
        if (snapshotPartnerLocked($s) && ($s['fs'] ?? '') === 'zfs' && preg_match(PARTNER_SNAP_RE, (string) ($s['name'] ?? ''))) {
            // ZFS lists a dataset's snapshots in the order they came into being: the last one is its newest. Only the
            // engine's own names count — the door lists no other to the sender, a transfer builds on no other: a copy
            // left with only another tool's snapshot (autosnap_…) would be sent whole
            $ds = (string) ($s['ds'] ?? '');
            $ctx['copies'][$ds] = ['n' => ($ctx['copies'][$ds]['n'] ?? 0) + 1, 'newest' => (string) ($s['id'] ?? '')];
        }
    }
    return $ctx;
}

// ===================================================================== partners: their copies here, their base among ours

const SNAPSHOT_PARTNER_BOOKMARK = 'uso-partner-';       // the engine's <dataset>#uso-partner-<id>: the last snapshot that partner got

/**
 * The snapshots a partner's next transfer builds on: what the engine noted as the last one each partner got of each
 * unit (state/partner-sent.json, {"<id>": {"<unit>": {"snap", "dataset", "time"}}} — its run writes it after every
 * transfer) for the partners and units settings.ini still sends. Read from the office's own files: the partner is
 * never asked, no pool touched. Tests: `$GLOBALS['snapshotEngine']['sent']`.
 *
 * @return array<string, list<array{id: string, name: string}>>  "<dataset>@<snapshot>" => the partners it is the base for
 */
function snapshotSharedRead(array $settings): array
{
    $t = $GLOBALS['snapshotEngine'] ?? [];
    $sent = array_key_exists('sent', $t) ? $t['sent'] : readJson(BACKUP_DATA_DIR . '/state/partner-sent.json');
    $out = [];
    if (!is_array($sent) || !$settings) {
        return $out;
    }
    foreach (backupPartnersFromSettings($settings) as $p) {
        foreach ($p['units'] as $unit) {
            $e = $sent[$p['id']][$unit] ?? null;
            if (is_array($e) && is_string($e['snap'] ?? null) && preg_match(PARTNER_SNAP_RE, $e['snap'])
                && is_string($e['dataset'] ?? null) && preg_match('#^[A-Za-z0-9][A-Za-z0-9_.:/ -]{0,255}$#D', $e['dataset'])) {
                $out["{$e['dataset']}@{$e['snap']}"][] = ['id' => $p['id'], 'name' => $p['name'] !== '' ? $p['name'] : $p['id']];
            }
        }
    }
    return $out;
}

/** The partners whose next transfer builds on this snapshot (one of Mr. Backupsy's on its own dataset) — [] for any other */
function snapshotSharedOf(array $s, array $ctx): array
{
    return ($s['fs'] ?? '') === 'zfs' && !is_array($s['partner'] ?? null) ? (array) ($ctx['shared'][($s['ds'] ?? '') . '@' . ($s['name'] ?? '')] ?? []) : [];
}

/**
 * Why a partner's copy (its pair still there) isn't deleted — a failure {key, params}, or null: it goes. Several at
 * once never (bulk_not_mine); without the page's tick (`partner_ok`) never (partner_copy: a request straight to the
 * agent, an older page); the last snapshot of its dataset never (partner_last: a copy without a snapshot takes no
 * transfer — the next one comes whole and the emptied dataset is put aside). A transfer of that unit under way is
 * looked at right before the destroy, under the door's own lock (snapshotPartnerGate()).
 *
 * @return array{key: string, params: array<string, string>}|null
 */
function snapshotPartnerRefusal(array $s, string $what, array $ctx): ?array
{
    $short = snapshotShortId((string) ($s['id'] ?? ''));
    $partner = (string) ($s['partner']['name'] ?? $s['partner']['id'] ?? PARTNER_PARENT);
    if ($what === 'bulk') {
        return ['key' => 'bulk_not_mine', 'params' => ['name' => $short, 'detail' => "$short — not one of Ms. Snapshotini's own: several at once are only hers, this one goes one at a time"]];
    }
    if (($s['fs'] ?? '') !== 'zfs' || !empty($s['partner']['place']) || empty($ctx['partner_ok'])) {
        return ['key' => 'partner_copy', 'params' => ['name' => $short, 'partner' => $partner]];
    }
    if (preg_match(PARTNER_SNAP_RE, (string) ($s['name'] ?? '')) && ($ctx['copies'][(string) ($s['ds'] ?? '')]['n'] ?? 0) < 2) {
        return ['key' => 'partner_last', 'params' => ['name' => $short, 'partner' => $partner,
            'detail' => "$short — the last snapshot of this copy of partner $partner: it stays"]];
    }
    return null;
}

/**
 * The door's gate for one of a pair's unit datasets, taken before a snapshot of it is destroyed: the unit's lock alone
 * (a receive holds it — never one unit twice) and the pair's lock shared (a send-back holds that one alone), both
 * without waiting, no living door process on this dataset whoever it serves (a restore ticket's send-back holds the
 * TICKET's lock, not the pair's: the door's own record of it, door-<pid>.json), and no interrupted transfer waiting on
 * the dataset (its receive_resume_token: the partial state builds on the newest snapshot). The handles are kept until
 * snapshotPartnerGateFree(); a door that knocks meanwhile answers «busy» and the sender comes again. Null: a transfer
 * runs or waits — nothing is deleted.
 *
 * @return list<resource>|null
 */
function snapshotPartnerGate(string $ds, string $zfs): ?array
{
    $d = partnerLookDataset($ds);
    if ($d === null || $d['id'] === null || $d['unit'] === null || str_contains($d['unit'], '/')) {
        return null;
    }
    $dir = partnerRunDir();
    if (!partnerDirReady($dir)) {
        return null;
    }
    $held = [];
    foreach (["$dir/{$d['id']}.unit-{$d['unit']}.lock" => LOCK_EX, "$dir/{$d['id']}.lock" => LOCK_SH] as $file => $how) {
        $h = is_link($file) ? false : @fopen($file, 'c');
        if (!$h || !flock($h, $how | LOCK_NB)) {
            if ($h) {
                fclose($h);
            }
            snapshotPartnerGateFree($held);
            return null;
        }
        $held[] = $h;
    }
    foreach (partnerLookDoors($dir) as $door) {
        if ($door['dataset'] === $ds) {
            snapshotPartnerGateFree($held);
            return null;
        }
    }
    [$exit, $out] = run([$zfs, 'get', '-H', '-p', '-o', 'value', 'receive_resume_token', $ds], 60);
    if ($exit !== 0 || !in_array(trim((string) $out), ['-', ''], true)) {
        snapshotPartnerGateFree($held);
        return null;
    }
    return $held;
}

/** @param list<resource> $held */
function snapshotPartnerGateFree(array $held): void
{
    foreach ($held as $h) {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

/**
 * A restore ticket that hands this pair's copies to a new server and hasn't ended (tickets.json: its 7 days not over,
 * not taken back on the gone server's card): the new server pulls unit after unit, snapshot after snapshot, and between
 * two of its requests nothing holds a lock — so while the ticket is open, nothing of these copies is deleted. Null: none.
 * Tests: `$GLOBALS['snapshotPartnerTickets']` (the tickets file).
 *
 * @return array{name: string, until: string}|null  the new server's name, when the ticket ends (local time)
 */
function snapshotPartnerTicket(string $ds, ?int $now = null): ?array
{
    $d = partnerLookDataset($ds);
    $now ??= time();
    foreach ($d !== null && $d['id'] !== null ? partnerLookTickets($GLOBALS['snapshotPartnerTickets'] ?? partnerDir() . '/tickets.json') : [] as $t) {
        if ($t['of'] === $d['id'] && $t['expires'] > $now) {
            return ['name' => $t['name'], 'until' => date('Y-m-d H:i', $t['expires'])];
        }
    }
    return null;
}

/**
 * The most recent snapshot of a partner's copy is about to go (behind the gate, looked at right before the destroy).
 * What it brought stays the dataset's own state afterwards, and a copy that holds anything beyond its most recent
 * snapshot takes no incremental stream — so she puts the head back herself, at once (snapshotPartnerHeadBack()), and
 * only when the head IS that snapshot now (`written` 0: nothing a person did is in it), the copy is `readonly=on`,
 * and no ZFS bookmark made after the snapshot before it is in the rollback's way (that would need -r, which destroys
 * it). Anything else: the snapshot stays, with a sentence that is true — deleting it would only make a copy that
 * already takes no transfer worse, or leave one that can't be put back. (No interrupted transfer waits: the gate.)
 * Not the most recent one of its dataset, or the only one: the head doesn't change, nothing to do.
 *
 * @return array{onto?: array{name: string, guid: string}, refuse?: array{key: string, params: array<string, string>}}
 */
function snapshotPartnerHead(string $ds, string $name, string $partner, string $zfs): array
{
    $full = "$ds@$name";
    $no = fn (string $key, string $detail, array $more = []): array => ['refuse' => ['key' => $key, 'params' => ['name' => $full, 'partner' => $partner, 'detail' => "$full — $detail"] + $more]];
    $snaps = snapshotPartnerSnaps($ds, $zfs);
    if ($snaps === null) {
        return $no('partner_unread', 'the copy could not be read: its newest snapshot stays');
    }
    $n = count($snaps);
    if ($n < 2 || $snaps[$n - 1]['name'] !== $name) {
        return [];
    }
    $onto = $snaps[$n - 2];
    [$exit, $out] = run([$zfs, 'get', '-H', '-p', '-o', 'property,value,source', 'written,readonly', $ds], 60);
    $got = [];
    foreach ($exit === 0 ? rows($out) : [] as $r) {
        $got[$r[0]] = (string) ($r[1] ?? '');
    }
    if (!ctype_digit($got['written'] ?? '') || !in_array($got['readonly'] ?? '', ['on', 'off'], true)) {
        return $no('partner_unread', 'the copy could not be read: its newest snapshot stays');
    }
    if ($got['readonly'] !== 'on') {
        return $no('partner_writable', "the copy is not read-only: its newest snapshot stays (zfs set readonly=on $ds)", ['copy' => $ds]);
    }
    if ((int) $got['written'] !== 0) {
        return $no('partner_changed', "the copy holds {$got['written']} bytes beyond it, written there or left by a deleted snapshot: its newest snapshot stays (to discard them: zfs rollback $full)");
    }
    [$exit, $out] = run([$zfs, 'list', '-H', '-p', '-t', 'bookmark', '-o', 'name,createtxg', '-d', '1', $ds], 60);
    if ($exit !== 0) {
        return $no('partner_unread', 'the copy could not be read: its newest snapshot stays');
    }
    foreach (rows($out) as $r) {
        if (str_starts_with($r[0], "$ds#") && (!ctype_digit($r[1] ?? '') || (int) $r[1] > $onto['txg'])) {
            return $no('partner_bookmark', "the ZFS bookmark {$r[0]} is in the way of putting the copy back to {$onto['name']}: its newest snapshot stays", ['bookmark' => $r[0]]);
        }
    }
    return ['onto' => ['name' => $onto['name'], 'guid' => $onto['guid']]];
}

/** @return list<array{name: string, guid: string, txg: int}>|null  a dataset's snapshots, the most recent last (createtxg); null: not read */
function snapshotPartnerSnaps(string $ds, string $zfs): ?array
{
    [$exit, $out] = run([$zfs, 'list', '-H', '-p', '-t', 'snapshot', '-o', 'name,guid,createtxg', '-s', 'createtxg', '-d', '1', $ds], 60);
    if ($exit !== 0) {
        return null;
    }
    $snaps = [];
    foreach (rows($out) as $r) {
        if (str_starts_with($r[0], "$ds@")) {
            if (!preg_match('/^\d{1,20}$/D', (string) ($r[1] ?? '')) || !ctype_digit((string) ($r[2] ?? ''))) {
                return null;
            }
            $snaps[] = ['name' => substr($r[0], strlen($ds) + 1), 'guid' => $r[1], 'txg' => (int) $r[2]];
        }
    }
    return $snaps;
}

/**
 * Right after the destroy, still behind the gate: the copy's head back to the snapshot that is the most recent now —
 * `zfs rollback <ds>@<it>`, never -r or -R (without them ZFS goes to the most recent snapshot only and destroys no
 * snapshot, clone or bookmark). Only when the deleted one is really gone and the most recent one is exactly the one
 * looked at before (name and guid). What goes is what the deleted snapshot brought: the head was that snapshot a few zfs
 * calls ago, the copy read-only, the door locked out — only root writing there by hand in that very moment would lose
 * it. A snapshot somebody else made in that moment is never destroyed for it (partner_head_newer). The ONE rollback the
 * office ever does on a partner's copy.
 *
 * @param array{name: string, guid: string} $onto
 * @return array{key: string, params: array<string, string>}|null  null: done (or nothing deleted); else what the action says
 */
function snapshotPartnerHeadBack(string $ds, string $name, array $onto, string $partner, string $zfs): ?array
{
    $snaps = snapshotPartnerSnaps($ds, $zfs);
    if ($snaps !== null && in_array($name, array_column($snaps, 'name'), true)) {
        return null;                    // not destroyed (said by the destroy itself): the head is as it was
    }
    $last = $snaps ? $snaps[count($snaps) - 1] : null;
    $err = 'the copy could not be read';
    if ($last !== null && $last['name'] === $onto['name'] && $last['guid'] === $onto['guid']) {
        [$exit, , $err] = run([$zfs, 'rollback', "$ds@{$onto['name']}"], 300);
        if ($exit === 0) {
            logLine("Ms. Snapshotini: $ds@$name (a copy of partner $partner) deleted - the copy put back to {$onto['name']}, its most recent snapshot now");
            return null;
        }
    }
    if ($last !== null && $last['name'] !== $onto['name'] && in_array($onto['guid'], array_column($snaps, 'guid'), true)) {
        logLine("Ms. Snapshotini: $ds@$name deleted, but $ds@{$last['name']} was made meanwhile: the copy not put back to {$onto['name']}");
        return ['key' => 'partner_head_newer', 'params' => ['name' => "$ds@$name", 'partner' => $partner, 'newer' => "$ds@{$last['name']}", 'target' => "$ds@{$onto['name']}",
            'detail' => "$ds@$name is deleted, but $ds@{$last['name']} was made meanwhile and the copy was not put back: zfs destroy $ds@{$last['name']}, then zfs rollback $ds@{$onto['name']}"]];
    }
    $why = substr(trim((string) preg_replace('/[^\x20-\x7e]/', '?', (string) $err)), 0, 200);
    logLine("Ms. Snapshotini: $ds@$name deleted, but the copy could not be put back to {$onto['name']}: $why");
    return ['key' => 'partner_head', 'params' => ['name' => "$ds@$name", 'partner' => $partner, 'snapshot' => $onto['name'], 'target' => "$ds@{$onto['name']}",
        'detail' => "$ds@$name is deleted, but the copy could not be put back to {$onto['name']} ($why) - it takes no transfer until: zfs rollback $ds@{$onto['name']}"]];
}

/**
 * snapshot.base: what her page says before one of Mr. Backupsy's a partner builds on is deleted — per partner whether
 * the engine's bookmark of it is there (`<dataset>#uso-partner-<id>` with this snapshot's guid: the next transfer goes
 * on from the bookmark), isn't (false: the next transfer sends everything anew), or wasn't looked at (null: its pool
 * sleeps — a sleeping pool is never asked). One `zfs get` per partner on this server; the partner is never asked.
 *
 * @return array{ok: true, partners: list<array{name: string, bookmark: bool|null}>}
 */
function snapshotBaseLook(string $id, array $seen = []): array
{
    // as she last saw it (the page looked right before); one she doesn't know yet — made since — is looked up once
    $state = snapshotKept() ?? [];
    $s = snapshotIndex($state)[$id] ?? null;
    if (!is_array($s)) {
        $state = snapshotScan(false);
        $s = snapshotIndex($state)[$id] ?? null;
    }
    if (!is_array($s)) {
        throw new Problem('snapshot_gone', ['name' => snapshotShortId($id)]);
    }
    snapshotRefuseOther($s, $seen);
    $ctx = snapshotLaneCtx(snapshotAll($state));
    $zfs = $GLOBALS['snapshotHost']['zfs'] ?? bin('zfs');
    $out = [];
    foreach (snapshotSource($s, $ctx)['lane'] === 'backup' ? snapshotSharedOf($s, $ctx) : [] as $p) {
        $mark = null;
        if (empty($s['asleep']) && $zfs) {
            [$exit, $guid] = run([$zfs, 'get', '-H', '-p', '-o', 'value', 'guid', $s['ds'] . '#' . SNAPSHOT_PARTNER_BOOKMARK . $p['id']], 60);
            $mark = $exit === 0 && trim((string) $guid) !== '' && trim((string) $guid) === (string) ($s['guid'] ?? '');
        }
        $out[] = ['name' => $p['name'], 'bookmark' => $mark];
    }
    return ['ok' => true, 'partners' => $out];
}

/** When a snapshot was made (its creation time; 0: not known — then it counts as old as can be) */
function snapshotMadeAt(array $s): int
{
    return is_int($s['t'] ?? null) ? max(0, $s['t']) : 0;
}

/** Where one of the engine's snapshots counts as «the newest»: its dataset (ZFS), the folder it lies in (btrfs) */
function snapshotEngineKey(array $s): string
{
    return ($s['fs'] ?? '') === 'btrfs' ? 'btrfs:' . dirname((string) ($s['path'] ?? '')) : 'zfs:' . (string) ($s['ds'] ?? '');
}

/**
 * Does Mr. Backupsy's newest here still stay? He is hired and has settings — and his settings don't say he left it:
 *   - ZFS <pool>/<share>[/…] (Unraid's layout): free only when settings.ini has that share with mode off; below a share
 *     he backs up, a VM's own dataset <pool>/<share>/<vm> is free when settings.ini has that VM with mode off (the engine
 *     leaves such a dataset out). A second part his settings don't name — the flash's dataset on a ZFS boot pool, a
 *     dataset that is no share — stays: the office can't know he left it;
 *   - a pool's own dataset and a btrfs disk hold every share on them: his while he backs up any share at all, or the
 *     flash by snapshot (the office never looks at the disk to know more — the cautious side: his newest stays).
 * No settings, not hired: free.
 */
function snapshotEngineHolds(array $s, array $ctx): bool
{
    if (empty($ctx['hired']) || empty($ctx['settings'])) {
        return false;
    }
    $settings = (array) $ctx['settings'];
    $off = fn (string $section): bool => in_array(backupSetting($settings, $section, 'mode', 'off'), ['off', ''], true);
    $parts = ($s['fs'] ?? '') === 'zfs' ? explode('/', (string) ($s['ds'] ?? '')) : [];
    if (isset($parts[1])) {
        if (in_array((string) ($s['ds'] ?? ''), (array) ($ctx['left'] ?? []), true)) {
            return false;                   // a share Unraid deleted: his last run says he leaves its dataset out (1.99.16)
        }
        if (!isset($settings["share|$parts[1]"])) {
            return true;                    // not a share his settings know: never «he left it»
        }
        if ($off("share|$parts[1]")) {
            return false;
        }
        return !(isset($parts[2]) && isset($settings["vm|$parts[2]"]) && backupSetting($settings, "vm|$parts[2]", 'mode', 'snapshot') === 'off');
    }
    foreach ($settings as $section => $_) {
        if (str_starts_with((string) $section, 'share|') && !$off((string) $section)) {
            return true;
        }
    }
    return backupSetting($settings, 'flash', 'mode') === 'snapshot';
}

/**
 * The datasets of shares Unraid deleted that only their snapshots keep - his last run (drift.json, code
 * share_deleted_snapshots, engine 2.69) says he leaves them out: his newest there is free. Without this the way his
 * warning names (delete its snapshots at Ms. Snapshotini) was refused here (1.99.16)
 *
 * @return list<string>
 */
function snapshotEngineLeft(): array
{
    $out = [];
    foreach ((array) (readJson(BACKUP_DATA_DIR . '/state/drift.json')['items'] ?? []) as $it) {
        if (is_array($it) && ($it['code'] ?? '') === 'share_deleted_snapshots') {
            foreach (explode(',', (string) ($it['params']['datasets'] ?? '')) as $ds) {
                if (($ds = trim($ds)) !== '') {
                    $out[] = $ds;
                }
            }
        }
    }
    return array_values(array_unique($out));
}

/** One of his snapshots that stays: his newest on its dataset or disk, while he still backs that up */
function snapshotEngineNewest(array $s, array $ctx): bool
{
    $newest = $ctx['newest'][snapshotEngineKey($s)] ?? null;
    return is_int($newest) && snapshotMadeAt($s) >= $newest && snapshotEngineHolds($s, $ctx);
}

/**
 * Every snapshot of a scan with whose it is: `src` = {lane, by, plan?} and, on one of Mr. Backupsy's that stays as his
 * newest, `newest` true; on one of his a partner's next transfer builds on, `shared` (the partners' names); on a
 * partner's copy `del` (ok | last) and, on the newest of its dataset, `newest`. The page shows and offers by these — an older page ignores them, a state without them (an
 * older agent's) makes the page fall back on its own reading of the names.
 */
function snapshotLaneMark(array $state): array
{
    $ctx = snapshotLaneCtx(snapshotAll($state));
    foreach (['zfs', 'btrfs', 'vm'] as $fs) {
        foreach ((array) ($state[$fs]['snapshots'] ?? []) as $i => $s) {
            if (!is_array($s)) {
                continue;
            }
            $src = snapshotSource($s, $ctx);
            $more = $src['lane'] === 'backup' && snapshotEngineNewest($s, $ctx) ? ['newest' => true] : [];
            if ($src['lane'] === 'backup' && ($for = snapshotSharedOf($s, $ctx))) {
                $more['shared'] = array_values(array_unique(array_column($for, 'name')));      // a partner's next transfer builds on it
            }
            if ($src['lane'] === 'partner' && $fs === 'zfs' && snapshotPartnerLocked($s) && empty($s['partner']['place'])) {
                // a partner's copy: `del` — it goes one at a time (ok) or is the last of the engine's in its dataset (last); the newest of them said too
                $of = $ctx['copies'][(string) ($s['ds'] ?? '')] ?? ['n' => 0, 'newest' => ''];
                $more['del'] = $of['n'] > 1 || !preg_match(PARTNER_SNAP_RE, (string) ($s['name'] ?? '')) ? 'ok' : 'last';
                $more += $of['newest'] === ($s['id'] ?? null) ? ['newest' => true] : [];
            }
            $state[$fs]['snapshots'][$i]['src'] = $src + $more;
        }
    }
    return $state;
}

/**
 * Why she doesn't do $what (delete | bulk | rename | hold) to this snapshot — a failure {key, params}, or null: she does.
 * Docker's layers, VM entries, a partner's locked copies, holds, clones and mounts are refused by the actions themselves,
 * as before. Every new key carries `detail`: an older page (which has no text for the key) shows it through
 * errors.unknown.
 *
 * @return array{key: string, params: array<string, string>}|null
 */
function snapshotLaneRefusal(array $s, string $what, array &$ctx): ?array
{
    $src = snapshotSource($s, $ctx);
    $short = snapshotShortId((string) ($s['id'] ?? ''));
    $lane = $src['lane'];
    if ($what === 'bulk') {
        return $lane === 'hers' ? null
            : ['key' => 'bulk_not_mine', 'params' => ['name' => $short, 'detail' => "$short — not one of Ms. Snapshotini's own: several at once are only hers, this one goes one at a time"]];
    }
    if ($what === 'rename') {
        if ($lane === 'backup') {
            return ['key' => 'engine_owns', 'params' => ['name' => $short, 'detail' => "$short — it is Mr. Backupsy's: not renamed, not held here"]];
        }
        return $lane === 'hers' ? null
            : ['key' => 'foreign_tool', 'params' => ['name' => $short, 'tool' => SNAPSHOT_TOOL_NAMES[$src['by']] ?? '',
                                                     'detail' => "$short — not made by Ms. Snapshotini: she doesn't rename it"]];
    }
    if ($lane !== 'backup') {
        return null;                    // delete, hold: hers, another tool's, unknown — one at a time
    }
    if ($what === 'hold') {
        return ['key' => 'engine_owns', 'params' => ['name' => $short, 'detail' => "$short — it is Mr. Backupsy's: not renamed, not held here"]];
    }
    // delete, one of his: never while his lock is held (a backup, a restore, a drill, a setup — she doesn't say which:
    // that is his to tell), never his newest while he still backs that up
    $ctx['running'] ??= backupScriptState()['running'];
    if ($ctx['running']) {
        return ['key' => 'engine_running', 'params' => ['name' => $short, 'detail' => "$short — Mr. Backupsy is at work: none of his snapshots is deleted meanwhile"]];
    }
    if (snapshotEngineNewest($s, $ctx)) {
        return ['key' => 'engine_newest', 'params' => ['name' => $short, 'detail' => "$short — Mr. Backupsy's newest here: it stays"]];
    }
    // the one a partner's next transfer builds on: only after the page's note (its dialog sends partner_ok)
    if (empty($ctx['partner_ok']) && ($for = snapshotSharedOf($s, $ctx))) {
        $names = implode(', ', array_unique(array_column($for, 'name')));
        return ['key' => 'partner_base', 'params' => ['name' => $short, 'partner' => $names,
            'detail' => "$short — the next transfer to $names builds on it: deleted only after the page's note"]];
    }
    return null;
}

// ===================================================================== her record of what she made

/*
 * data/snapshot/made.json (the folder of root's own her deletions' record lies in): what was made on her page —
 *   {"v": 1, "zfs": {"<guid>": {"t": <when noted>, "pool": "<pool>", "ds": "<dataset>"}}, "btrfs": {"<snapshot folder>": <its creation time>}}
 * ZFS by guid (a rename keeps it) and the dataset it was made on (a copy sent to another dataset or pool keeps the guid:
 * that one is the other tool's — snapshotSource(); an entry without `ds` proves nothing), btrfs by path and creation
 * time (a rename of hers moves the entry). Only entries in
 * exactly this shape count; a file she can't read is «nothing made» — those snapshots are then «unknown» and go one at a
 * time, never the other way round. A plan's snapshot she renames is noted too: it was hers and stays hers.
 */
function snapshotMadeFile(): string
{
    return dirname(snapshotRecordFile()) . '/made.json';
}

/** @return array{zfs: array<string, array{t: int, pool: string, ds?: string}>, btrfs: array<string, int>} */
function snapshotMadeRead(): array
{
    $out = ['zfs' => [], 'btrfs' => []];
    $file = snapshotMadeFile();
    $st = @lstat($file);
    if (!$st || ($st['mode'] & 0170000) !== 0100000 || $st['uid'] !== 0 || ($st['mode'] & 0077)) {
        return $out;                        // none, or one others could have written: nothing made
    }
    $j = readJson($file);
    if (!is_array($j) || ($j['v'] ?? null) !== 1) {
        return $out;
    }
    foreach ((array) ($j['zfs'] ?? []) as $guid => $e) {
        if (preg_match('/^\d{1,20}$/D', (string) $guid) && is_array($e) && is_int($e['t'] ?? null) && is_string($e['pool'] ?? null)) {
            $out['zfs'][(string) $guid] = ['t' => $e['t'], 'pool' => $e['pool']] + (is_string($e['ds'] ?? null) ? ['ds' => $e['ds']] : []);
        }
    }
    foreach ((array) ($j['btrfs'] ?? []) as $path => $t) {
        if (is_string($path) && str_starts_with($path, '/mnt/') && is_int($t)) {
            $out['btrfs'][$path] = $t;
        }
    }
    return $out;
}

/**
 * Notes snapshots as made by her ($ids, looked up in $state — the scan right after), and forgets with it: a btrfs path
 * given in $moved (old path => new path, her rename), ZFS entries whose pool this scan listed awake without that guid
 * (deleted), and the oldest beyond SNAPSHOT_MADE_MAX. Can't be written: said in the log — those snapshots are «unknown».
 *
 * @param list<string>          $ids
 * @param array<string, string> $moved
 */
function snapshotMadeNote(array $ids, array $state, array $moved = []): void
{
    $index = snapshotIndex($state);
    $made = snapshotMadeRead();
    foreach ($moved as $from => $to) {
        unset($made['btrfs'][$from]);
    }
    $now = time();
    foreach ($ids as $id) {
        $s = $index[$id] ?? null;
        if (!is_array($s)) {
            continue;
        }
        if ($s['fs'] === 'zfs' && preg_match('/^\d{1,20}$/D', (string) ($s['guid'] ?? ''))) {
            $made['zfs'][(string) $s['guid']] = ['t' => $now, 'pool' => (string) $s['pool'], 'ds' => (string) $s['ds']];
        } elseif ($s['fs'] === 'btrfs' && is_int($s['t'] ?? null) && $s['t'] > 0) {
            $made['btrfs'][(string) $s['path']] = $s['t'];
        }
    }
    $awake = [];
    foreach ((array) ($state['zfs']['pools'] ?? []) as $p) {
        if (is_array($p) && empty($p['asleep'])) {
            $awake[(string) ($p['name'] ?? '')] = true;
        }
    }
    $there = [];
    foreach ((array) ($state['zfs']['snapshots'] ?? []) as $s) {
        $there[(string) ($s['guid'] ?? '')][(string) ($s['ds'] ?? '')] = true;
    }
    $made['zfs'] = array_filter($made['zfs'], fn (array $e, int|string $guid): bool => !isset($awake[$e['pool']])
        || (isset($e['ds']) ? isset($there[(string) $guid][$e['ds']]) : isset($there[(string) $guid])), ARRAY_FILTER_USE_BOTH);
    uasort($made['zfs'], fn (array $a, array $b): int => $b['t'] <=> $a['t']);
    $made['zfs'] = array_slice($made['zfs'], 0, SNAPSHOT_MADE_MAX, true);
    arsort($made['btrfs']);
    $made['btrfs'] = array_slice($made['btrfs'], 0, SNAPSHOT_MADE_MAX, true);
    if (!snapshotRecordReady()) {
        logLine('Ms. Snapshotini: could not note what she made in ' . snapshotMadeFile());
        return;
    }
    try {
        writeAtomic(snapshotMadeFile(), jsonEncode(['v' => 1, 'zfs' => (object) $made['zfs'], 'btrfs' => (object) $made['btrfs']]), 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Ms. Snapshotini: could not note what she made in ' . snapshotMadeFile());
    }
}

// ===================================================================== several at once: the job

function snapshotBulkFile(): string
{
    return dirname(snapshotRecordFile()) . '/bulk.json';
}

/** «Stop» asked on the page: the id of the job it is for, beside the job's file — the job looks before every piece */
function snapshotBulkStopFile(): string
{
    return dirname(snapshotRecordFile()) . '/bulk.stop';
}

/** Was this job asked to stop? (Only a plain file naming exactly its id counts.) */
function snapshotBulkStopAsked(string $id): bool
{
    $file = snapshotBulkStopFile();
    return is_file($file) && !is_link($file) && trim((string) @file_get_contents($file, false, null, 0, 200)) === $id;
}

function snapshotBulkLock(): string
{
    return RUN_DIR . '/snapshot-bulk.lock';
}

/** The job as its file has it — null: none, or not one in exactly her shape */
function snapshotBulkRead(): ?array
{
    $j = readJson(snapshotBulkFile());
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_string($j['id'] ?? null) || !is_array($j['ids'] ?? null) || !is_int($j['started'] ?? null)
        || !in_array($j['state'] ?? null, ['queued', 'running', 'done', 'stopped'], true) || !is_int($j['done'] ?? null) || !is_int($j['deleted'] ?? null)) {
        return null;
    }
    foreach ($j['ids'] as $id) {
        if (!is_string($id) || !snapshotIdOk($id)) {
            return null;
        }
    }
    $j['ids'] = array_values($j['ids']);
    $j['seen'] = array_filter((array) ($j['seen'] ?? []), 'is_string');
    return $j;
}

function snapshotBulkWrite(array $job): void
{
    if (!snapshotRecordReady()) {
        throw new Problem('command_failed', ['detail' => 'cannot write ' . snapshotBulkFile()]);
    }
    writeAtomic(snapshotBulkFile(), jsonEncode($job), 0600, 0, 0);
}

/**
 * Does a job hold its lock right now? Looked up in the kernel's list (flockHeld()), never by taking the lock: the job
 * tries it once when atd starts it — a probe holding it that instant would make the job give up. (The lock is in RAM:
 * nothing of it keeps a pool busy.)
 */
function snapshotBulkLocked(): bool
{
    return is_file(snapshotBulkLock()) && flockHeld(snapshotBulkLock());
}

/**
 * The job for the page, without its list: state queued | running | done | stopped (why: array | user) | interrupted
 * (its file says queued or running and nothing holds the lock: killed, the server restarted, atd never started it — what
 * it had not reached stays), how far it is, what it could not delete. Null: none.
 */
function snapshotBulkPublic(?int $now = null): ?array
{
    $j = snapshotBulkRead();
    if ($j === null) {
        return null;
    }
    $state = $j['state'];
    if (in_array($state, ['queued', 'running'], true) && !snapshotBulkLocked()
        && ($state === 'running' || ($now ?? time()) - $j['started'] > SNAPSHOT_BULK_QUEUED)) {
        $state = 'interrupted';
    }
    $failures = array_values(array_filter((array) ($j['failures'] ?? []), fn ($f) => is_array($f) && is_string($f['key'] ?? null)));
    return [
        'id'       => $j['id'],
        'state'    => $state,
        'running'  => in_array($state, ['queued', 'running'], true),
        'stopping' => in_array($state, ['queued', 'running'], true) && snapshotBulkStopAsked($j['id']),     // «Stop» asked: it ends before its next piece
        'total'    => count($j['ids']),
        'done'     => min($j['done'], count($j['ids'])),
        'deleted'  => $j['deleted'],
        'failed'   => is_int($j['failed'] ?? null) ? $j['failed'] : count($failures),
        'failures' => array_slice($failures, 0, 20),
        'started'  => $j['started'],
        'finished' => is_int($j['finished'] ?? null) ? $j['finished'] : null,
        'why'      => is_string($j['why'] ?? null) ? $j['why'] : null,
    ];
}

/**
 * snapshot.bulk_delete: several of her own, as a job. Refused as a whole — nothing queued — when one of them isn't hers
 * (bulk_not_mine: the first one named, `n` how many), when there are more than SNAPSHOT_BULK_MAX (bulk_too_many) or a
 * job is still at work (bulk_running). What is gone meanwhile or sleeps is the job's to say. $wake: the sleeping pools
 * too (asked for on the page); without it those stay and are named in the result. $seen (snapshotSeen()) goes into the
 * job's file: each piece asks it again.
 */
function snapshotBulkStart(array $ids, bool $wake, array $seen = []): array
{
    if (count($ids) > SNAPSHOT_BULK_MAX) {
        throw new Problem('bulk_too_many', ['n' => count($ids), 'max' => SNAPSHOT_BULK_MAX,
            'detail' => count($ids) . ' snapshots at once — at most ' . SNAPSHOT_BULK_MAX . ' in one go']);
    }
    $now = snapshotBulkPublic();
    if ($now !== null && $now['running']) {
        throw new Problem('bulk_running', ['detail' => 'a deletion of several snapshots is still at work']);
    }
    $state = snapshotScan(false);
    $all = snapshotAll($state);
    $ctx = snapshotLaneCtx($all);
    $index = snapshotIndex($state);
    $foreign = [];
    foreach ($ids as $id) {
        if (isset($index[$id]) && ($f = snapshotLaneRefusal($index[$id], 'bulk', $ctx)) !== null) {
            $foreign[] = $f;
        }
    }
    if ($foreign) {
        throw new Problem('bulk_not_mine', ['n' => count($foreign)] + $foreign[0]['params']);
    }
    $job = ['v' => 1, 'id' => date('Ymd-His') . '-' . bin2hex(random_bytes(3)), 'started' => time(), 'wake' => $wake, 'ids' => array_values($ids),
            'seen' => (object) array_intersect_key($seen, array_flip($ids)),
            'state' => 'queued', 'done' => 0, 'deleted' => 0, 'failed' => 0, 'failures' => []];
    @unlink(snapshotBulkStopFile());        // an older job's «Stop» is not this one's
    snapshotBulkWrite($job);
    try {
        ($GLOBALS['snapshotBulkLaunch'] ?? fn () => hostLaunch('snapshot-bulk', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'snapshot-bulk']))();
    } catch (Throwable $e) {
        @unlink(snapshotBulkFile());        // never a job that says «queued» and nothing to start it
        throw $e;
    }
    logLine('Ms. Snapshotini: ' . count($ids) . ' of her snapshots to delete, handed over as a job (' . $job['id'] . ')');
    $state['bulk'] = snapshotBulkPublic();
    return ['ok' => true, 'bulk' => $state['bulk'], 'state' => $state];
}

/** snapshot.bulk_clear: the result of a job that ended, read and put away (never one still at work) */
function snapshotBulkClear(): array
{
    $now = snapshotBulkPublic();
    if ($now !== null && $now['running']) {
        throw new Problem('bulk_running', ['detail' => 'a deletion of several snapshots is still at work']);
    }
    if (is_file(snapshotBulkFile()) && !is_link(snapshotBulkFile())) {
        @unlink(snapshotBulkFile());
    }
    @unlink(snapshotBulkStopFile());
    return ['ok' => true, 'state' => snapshotScan(false)];
}

/**
 * snapshot.bulk_stop: the job at work ends before its next piece (the piece at hand is finished — a destroy is never cut
 * off): «stopped by you», with what it had done. No job at work: nothing to stop, said as it is (`bulk` as it is now).
 */
function snapshotBulkStop(): array
{
    $now = snapshotBulkPublic();
    if ($now !== null && $now['running']) {
        if (!snapshotRecordReady()) {
            throw new Problem('command_failed', ['detail' => 'cannot write ' . snapshotBulkStopFile()]);
        }
        writeAtomic(snapshotBulkStopFile(), $now['id'] . "\n", 0600, 0, 0);
        logLine("Ms. Snapshotini: the job {$now['id']} was asked to stop");
        $now = snapshotBulkPublic();
    }
    return ['ok' => true, 'bulk' => $now];
}

/**
 * `php agent.php job snapshot-bulk`: the job. One at a time (its lock); in pieces — before each: is she still hired, does
 * the array still run, was «Stop» asked on the page (else it ends there: stopped, the rest stays); each piece through snapshotDelete() as a bulk (her
 * own only, checked again against a fresh scan; the intent line before every destroy). $host: the tests' stand-ins —
 * hired(), array(), delete(array $ids, bool $wake, array $seen), now (the time it starts at).
 */
function snapshotBulkJob(?array $host = null): int
{
    @mkdir(RUN_DIR, 0700, true);
    $lock = @fopen(snapshotBulkLock(), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 0;                           // one is at work
    }
    $job = snapshotBulkRead();
    if ($job === null || !in_array($job['state'], ['queued', 'running'], true)) {
        flock($lock, LOCK_UN);
        return 0;
    }
    // «running», and its lock was free: that job was killed (the server went down) and atd starts it anew — her page has said
    // «interrupted — what it didn't reach stays» since then (snapshotBulkPublic()), so it ends here. The file stays as it is
    if ($job['state'] === 'running') {
        logLine("Ms. Snapshotini: the job {$job['id']} was interrupted ({$job['done']} of " . count($job['ids']) . ' looked at) — started anew it deletes nothing, the rest stays');
        flock($lock, LOCK_UN);
        return 0;
    }
    // started too late (atd was away, the queue handed over again after a restart): her page has said «interrupted — what
    // it didn't reach stays» since then (snapshotBulkPublic()), so nothing is deleted any more. The file stays as it is
    if (($host['now'] ?? time()) - $job['started'] > SNAPSHOT_BULK_QUEUED) {
        logLine("Ms. Snapshotini: the job {$job['id']} was started too late — nothing deleted, what it names stays");
        flock($lock, LOCK_UN);
        return 0;
    }
    $hired = $host['hired'] ?? fn (): bool => deskHired('snapshot');
    $array = $host['array'] ?? fn (): bool => arrayRunning();
    $letGo = fn (): bool => !$hired();     // asked again after every piece (a let-go takes her folder away meanwhile)
    $delete = $host['delete'] ?? fn (array $ids, bool $wake, array $seen): array => snapshotDelete($ids, false, $wake, false, true, $seen);
    snapshotKept();                          // a job of its own: what she last saw of the sleeping pools stays as it was
    // her record takes a line only while she is hired: let go during a piece, her folder is cleared away — a destroy still
    // to come in that piece never makes it anew (snapshotRecord())
    $GLOBALS['snapshotRecordHired'] = $hired;
    $job['state'] = 'running';
    $job['pid'] = getmypid();
    $save = function () use (&$job): bool {
        try {
            snapshotBulkWrite($job);
            return true;
        } catch (Throwable $e) {
            return false;                   // the data folder went away (the array stops): nothing more to say there
        }
    };
    $save();
    $wake = !empty($job['wake']);
    $why = null;
    foreach (array_chunk(array_slice($job['ids'], $job['done']), SNAPSHOT_BULK_CHUNK) as $chunk) {
        if (!$hired()) {
            $why = 'let_go';
            break;
        }
        if (!$array()) {
            $why = 'array';
            break;
        }
        if (snapshotBulkStopAsked($job['id'])) {
            $why = 'user';
            break;
        }
        try {
            $r = $delete($chunk, $wake, $job['seen']);
        } catch (Problem $p) {
            $r = ['deleted' => [], 'failures' => [['key' => $p->key, 'params' => $p->params]]];
        } catch (Throwable $e) {
            $r = ['deleted' => [], 'failures' => [['key' => 'command_failed', 'params' => ['detail' => $e->getMessage()]]]];
        }
        $job['done'] += count($chunk);
        $job['deleted'] += count((array) ($r['deleted'] ?? []));
        foreach ((array) ($r['failures'] ?? []) as $f) {
            $job['failed']++;
            if (count($job['failures']) < SNAPSHOT_BULK_FAILURES && is_array($f) && is_string($f['key'] ?? null)) {
                $job['failures'][] = ['key' => $f['key'], 'params' => array_filter((array) ($f['params'] ?? []), 'is_scalar')];
            }
        }
        if ($letGo()) {
            $why = 'let_go';                // let go during this piece: her folder is gone — never written anew
            break;
        }
        if (!$save()) {
            $why = 'array';
            break;
        }
    }
    if ($why === 'let_go') {
        // she was let go: her folder is cleared away with her — nothing written into it any more
        logLine("Ms. Snapshotini: the job {$job['id']} ends — she isn't hired any more ({$job['done']} of " . count($job['ids']) . ' looked at)');
        unset($GLOBALS['snapshotRecordHired']);
        flock($lock, LOCK_UN);
        return 0;
    }
    $job['state'] = $why === null ? 'done' : 'stopped';
    $job['finished'] = time();
    if ($why !== null) {
        $job['why'] = $why;
    }
    unset($job['pid']);
    $save();
    @unlink(snapshotBulkStopFile());
    logLine(sprintf('Ms. Snapshotini: the job %s %s — %d of %d deleted%s', $job['id'],
        $why === null ? 'is done' : ($why === 'user' ? 'stopped (asked on the page)' : 'stopped (the array stops)'),
        $job['deleted'], count($job['ids']), $job['failed'] ? ", {$job['failed']} not" : ''));
    if ($why === null) {
        try {
            snapshotScan(false);            // her state with the result, for a page opened later
        } catch (Throwable $e) {
            logLine('Ms. Snapshotini: the look after the job: ' . $e->getMessage());
        }
    }
    unset($GLOBALS['snapshotRecordHired']);
    flock($lock, LOCK_UN);
    return 0;
}
