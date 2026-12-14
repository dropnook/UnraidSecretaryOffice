<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini and the partners (task partner-snaps, 2026-12-14): a partner's copies here go one at a time after the
 * page's tick — never the last one of a dataset, never while a transfer of that unit runs or waits —, and the one of
 * Mr. Backupsy's a partner's next transfer builds on is marked and goes only after the page's note. Every refusal is
 * asked of the agent's own action, as a request sent straight to it (the fixture of tests/snapshot-lanes-tests.php).
 */
function testSnapshotPartnerCopies(): void
{
    if (posix_geteuid() !== 0) {
        check('partner copies: root only (the pairs file, the door\'s RAM folder) — not run here', true);
        return;
    }
    $fx = snapLanesFixture('partner');
    $tmp = $fx['tmp'];
    $id = 'a1b2c3d4';
    $pp = 'tank/' . PARTNER_PARENT;
    $docs = "$pp/$id/share-docs";
    $pics = "$pp/$id/share-pics";
    $left = "$pp/0badc0de/share-old";
    file_put_contents("$tmp/zfs-ds.txt", "$pp\tfilesystem\t900\t9000\t96\t0\tnone\n$pp/$id\tfilesystem\t800\t9000\t96\t0\tnone\n"
        . "$docs\tfilesystem\t500\t9000\t400\t100\tlegacy\n$pics\tfilesystem\t300\t9000\t200\t100\tlegacy\n"
        . "$pp/0badc0de\tfilesystem\t100\t9000\t96\t0\tnone\n$left\tfilesystem\t100\t9000\t90\t10\tlegacy\n", FILE_APPEND);
    partnerPairsWrite([partnerTestPair($id, ['name' => 'vault'])], "$tmp/pairs.json");
    $GLOBALS['snapshotEngine'] = ['hired' => true, 'running' => false,
        'settings' => ['general' => [], 'partner|' . $id => ['name' => ['vault'], 'address' => ['192.168.77.2'], 'port' => ['22']],
                       'share|photos' => ['mode' => ['snapshot'], 'partner' => [$id]], 'share|films' => ['mode' => ['snapshot']]],
        'sent' => [$id => ['share:photos' => ['snap' => 'uso-backup-20261201-0100', 'dataset' => 'tank/photos', 'time' => 1],
                           'share:films' => ['snap' => 'uso-backup-20261201-0100', 'dataset' => 'tank/films', 'time' => 1]]]];
    $s = fn (int $day) => sprintf('uso-backup-202612%02d-0100', $day);
    $all = ["$docs@{$s(1)}" => '101', "$docs@{$s(2)}" => '102', "$docs@{$s(3)}" => '103', "$pics@{$s(3)}" => '203', "$left@{$s(1)}" => '301',
            "tank/photos@{$s(1)}" => '401', "tank/photos@{$s(2)}" => '402', "tank/films@{$s(1)}" => '501', "tank/films@{$s(2)}" => '502'];
    $fx['set']($all);
    $act = function (string $action, array $r) {
        try {
            return (desks()['snapshot']['actions'][$action])($r);
        } catch (Problem $p) {
            return ['problem' => $p->key, 'params' => $p->params];
        }
    };
    $keys = fn (array $r): array => array_column((array) ($r['failures'] ?? []), 'key');
    $one = fn (string $full, array $more = []) => $act('delete', $more + ['ids' => ["zfs:$full"], 'unmount' => false, 'wake' => false]);

    // ---- her state: what the page offers by
    $state = snapshotScan(false);
    $src = array_column(array_map(fn ($x) => ['id' => substr($x['id'], 4), 'src' => $x['src'] ?? []], $state['zfs']['snapshots']), 'src', 'id');
    same('partner copies: the state — one of several goes (del ok), the newest of its dataset said, the only one of a dataset is the last',
        [['partner', 'ok', null], ['partner', 'ok', true], ['partner', 'last', true]],
        array_map(fn ($n) => [$src[$n]['lane'] ?? null, $src[$n]['del'] ?? null, $src[$n]['newest'] ?? null], ["$docs@{$s(1)}", "$docs@{$s(3)}", "$pics@{$s(3)}"]));
    same('partner copies: the state — a leftover of an ended pair carries no such mark (it goes as before)', [null, 'partner'], [$src["$left@{$s(1)}"]['del'] ?? null, $src["$left@{$s(1)}"]['lane'] ?? null]);
    same('the shared one: the state names the partner whose next transfer builds on it — on Mr. Backupsy\'s, by the engine\'s record; his newest is not it',
        [['vault'], null, true], [$src["tank/photos@{$s(1)}"]['shared'] ?? null, $src["tank/photos@{$s(2)}"]['shared'] ?? null, $src["tank/photos@{$s(2)}"]['newest'] ?? null]);
    same('the shared one: a unit settings.ini no longer sends to that partner is no base (the record is older than the setup)', null, $src["tank/films@{$s(1)}"]['shared'] ?? null);

    // ---- a partner's copy: every refusal, the request sent straight to the agent
    $fx['calls']();
    same('partner copies: without the page\'s tick — partner_copy, nothing destroyed', [['partner_copy'], []], [$keys($one("$docs@{$s(1)}")), $fx['calls']()]);
    same('partner copies: partner_ok must be true itself (a string is no tick)', 'bad_request', $act('delete', ['ids' => ["zfs:$docs@{$s(1)}"], 'unmount' => false, 'wake' => false, 'partner_ok' => 'yes'])['problem'] ?? null);
    $r = $act('delete', ['ids' => ["zfs:$docs@{$s(1)}", "zfs:$docs@{$s(2)}"], 'unmount' => false, 'wake' => false, 'partner_ok' => true]);
    same('partner copies: two at once, ticked or not — bulk_not_mine for each, nothing destroyed', [['bulk_not_mine', 'bulk_not_mine'], []], [$keys($r), $fx['calls']()]);
    same('partner copies: the job for several refuses them as a whole', 'bulk_not_mine', $act('bulk_delete', ['ids' => ["zfs:$docs@{$s(1)}", "zfs:$docs@{$s(2)}"], 'wake' => false])['problem'] ?? null);
    $r = $one("$pics@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: the last one of a dataset — partner_last, with the partner\'s name and an English detail, nothing destroyed',
        [['partner_last'], 'vault', true, []], [$keys($r), $r['failures'][0]['params']['partner'] ?? null, str_contains((string) ($r['failures'][0]['params']['detail'] ?? ''), 'the last snapshot'), $fx['calls']()]);
    same('partner copies: another one under the same name than the page showed — snapshot_other', ['snapshot_other'],
        $keys($one("$docs@{$s(1)}", ['partner_ok' => true, 'seen' => ["zfs:$docs@{$s(1)}" => '999']])));
    // a transfer of that unit: a receive holds the unit's lock, a send-back the pair's alone, an interrupted one left a token
    $run = partnerRunDir();
    @mkdir($run, 0700, true);
    $destroys = fn () => array_values(preg_grep('/^zfs destroy/', $fx['calls']()));
    $h = fopen("$run/$id.unit-share-docs.lock", 'c');
    flock($h, LOCK_EX);
    $r = $one("$docs@{$s(1)}", ['partner_ok' => true]);
    same('partner copies: a receive of that unit under way (the door\'s unit lock) — partner_transfer, nothing destroyed', [['partner_transfer'], 'vault', []],
        [$keys($r), $r['failures'][0]['params']['partner'] ?? null, $destroys()]);
    flock($h, LOCK_UN);
    fclose($h);
    $h = fopen("$run/$id.lock", 'c');
    flock($h, LOCK_EX);
    same('partner copies: a send-back of that pair under way (the pair\'s lock alone) — partner_transfer', [['partner_transfer'], []], [$keys($one("$docs@{$s(1)}", ['partner_ok' => true])), $destroys()]);
    flock($h, LOCK_UN);
    flock($h, LOCK_SH);
    file_put_contents("$tmp/get.txt", "1-abcdef0123-c8-789c0123456789\n");
    same('partner copies: receives of other units go on (the pair\'s lock shared), but an interrupted transfer waits on this copy (its resume token) — partner_transfer',
        [['partner_transfer'], []], [$keys($one("$docs@{$s(1)}", ['partner_ok' => true])), $destroys()]);
    @unlink("$tmp/get.txt");
    @unlink("$tmp/get.txt");
    flock($h, LOCK_UN);
    // a door at work on this dataset for somebody else — a restore ticket's send-back holds the TICKET's lock, neither the
    // unit's nor the pair's (the second reader's F4): the door's own record of a living process is enough
    $door = "$run/door-" . getmypid() . '.json';
    file_put_contents($door, json_encode(['pid' => getmypid(), 'pair' => '0a0b0c0d', 'unit' => 'share:docs', 'snap' => $s(2), 'dataset' => $docs, 'since' => 1, 'children' => [], 'send_back' => true]));
    chmod($door, 0600);
    same('partner copies: a ticket\'s send-back of this copy under way (a living door process on the dataset, no lock of the pair) — partner_transfer, nothing destroyed',
        [['partner_transfer'], []], [$keys($one("$docs@{$s(1)}", ['partner_ok' => true])), $destroys()]);
    file_put_contents($door, json_encode(['pid' => getmypid(), 'pair' => '0a0b0c0d', 'unit' => 'share:pics', 'snap' => $s(3), 'dataset' => $pics, 'since' => 1, 'children' => [], 'send_back' => true]));
    $GLOBALS['snapshotPartnerTickets'] = "$tmp/tickets.json";
    $ticket = fn (int $expires) => ['id' => '0a0b0c0d', 'of' => $id, 'name' => 'NewTower', 'address' => '192.168.77.9', 'from' => '192.168.77.9', 'key' => 'SHA256:' . str_repeat('E', 43),
        'created' => $expires - 7 * 86400, 'expires' => $expires, 'units' => ['share:pics']];
    $ends = time() + 3 * 86400;
    partnerWritePrivate("$tmp/tickets.json", ['v' => 1, 'tickets' => [$ticket($ends)]]);
    $r = $one("$docs@{$s(1)}", ['partner_ok' => true]);
    same('partner copies: a restore ticket for this pair is open (between two requests of its pull nothing holds a lock) — partner_ticket with the new server and its end, whatever unit it was given for',
        [['partner_ticket'], 'vault', 'NewTower', date('Y-m-d H:i', $ends), []],
        [$keys($r), $r['failures'][0]['params']['partner'] ?? null, $r['failures'][0]['params']['server'] ?? null, $r['failures'][0]['params']['until'] ?? null, $destroys()]);
    partnerWritePrivate("$tmp/tickets.json", ['v' => 1, 'tickets' => [['of' => 'ffff0000'] + $ticket($ends)]]);
    same('partner copies: … a ticket for another pair\'s copies is none of this copy\'s (a door at work on ANOTHER dataset neither)', [], $keys($one("$docs@{$s(1)}", ['partner_ok' => true]) + ['failures' => []]));
    $fx['set']($all);
    partnerWritePrivate("$tmp/tickets.json", ['v' => 1, 'tickets' => [$ticket(time() - 60)]]);
    same('partner copies: … a ticket that ended is none', [], $keys($one("$docs@{$s(1)}", ['partner_ok' => true]) + ['failures' => []]));
    $fx['set']($all);
    @unlink($door);
    @unlink("$tmp/tickets.json");
    $h = fopen("$run/$id.lock", 'c');
    flock($h, LOCK_SH);
    same('partner copies: all of them still there', count($all), count($fx['names']()));
    $fx['record']();
    $fx['calls']();

    // ---- and then it goes: an old one, the newest too — one at a time, behind the door's gate, in her record
    $r = $one("$docs@{$s(1)}", ['partner_ok' => true]);
    same('partner copies: ticked, one of several, no transfer — destroyed (other units\' receives going on)', [["zfs:$docs@{$s(1)}"], [], ["zfs destroy $docs@{$s(1)}"]],
        [$r['deleted'] ?? null, $keys($r), $destroys()]);
    same('partner copies: … her record says «deleting» before and «deleted» after', [['deleting', [$s(1)]], ['deleted', [$s(1)]]],
        array_map(fn ($e) => [$e['do'] ?? null, $e['names'] ?? null], $fx['record']()));
    flock($h, LOCK_UN);
    fclose($h);
    $free = fopen("$run/$id.unit-share-docs.lock", 'c');
    same('partner copies: … the door\'s locks are free again afterwards', true, flock($free, LOCK_EX | LOCK_NB));
    flock($free, LOCK_UN);
    fclose($free);
    // ---- the most recent one of a copy: what it brought stays in the dataset's head, and such a copy takes no transfer —
    // she puts the head back herself, at once, behind the same gate (the second reader's S1: a person's edit
    // made later is never taken along). Looked at right before the destroy: the head IS that snapshot, read-only,
    // no bookmark in the way — else the snapshot stays, with a sentence of its own
    $backs = fn () => array_values(preg_grep('/^zfs (destroy|rollback) /', $fx['calls']()));
    $prop = fn (array $p) => file_put_contents("$tmp/props.json", json_encode([$docs => $p]));
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1]));
    $prop(['written' => '200000', 'readonly' => 'on']);
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: the newest of a copy somebody wrote into (it holds bytes beyond that snapshot) — partner_changed, nothing destroyed, nothing rolled back',
        [['partner_changed'], 'vault', [], []], [$keys($r), $r['failures'][0]['params']['partner'] ?? null, $r['deleted'] ?? null, $backs()]);
    check('partner copies: … its sentence in the log names no culprit and the command that discards them', str_contains($r['failures'][0]['params']['detail'] ?? '', 'written there or left by a deleted snapshot')
        && str_contains($r['failures'][0]['params']['detail'] ?? '', "zfs rollback $docs@{$s(3)}"));
    $prop(['written' => '0', 'readonly' => 'off']);
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: … of a copy that is not read-only — partner_writable with the copy to set it on, nothing destroyed', [['partner_writable'], $docs, []], [$keys($r), $r['failures'][0]['params']['copy'] ?? null, $backs()]);
    @unlink("$tmp/props.json");
    same('partner copies: … of a copy that can\'t be read — partner_unread (not «not read-only»), nothing destroyed', [['partner_unread'], []], [$keys($one("$docs@{$s(3)}", ['partner_ok' => true])), $backs()]);
    $prop(['written' => '0', 'readonly' => 'on']);
    file_put_contents("$tmp/bookmarks.txt", "$docs#old\t1\n$docs#syncoid_x\t1800000000\n");
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: … a ZFS bookmark made after the one before it is in the rollback\'s way — partner_bookmark with its name (an older bookmark is none), nothing destroyed',
        [['partner_bookmark'], "$docs#syncoid_x", []], [$keys($r), $r['failures'][0]['params']['bookmark'] ?? null, $backs()]);
    file_put_contents("$tmp/bookmarks.txt", "$docs#old\t1\n");
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: the newest of a clean, read-only copy — destroyed, then at once the head back to the one that is the most recent now (zfs rollback, no -r, no -R)',
        [["zfs:$docs@{$s(3)}"], [], ["zfs destroy $docs@{$s(3)}", "zfs rollback $docs@{$s(2)}"]], [$r['deleted'] ?? null, $keys($r), $backs()]);
    $free = fopen("$run/$id.unit-share-docs.lock", 'c');
    same('partner copies: … the door\'s locks are free again after it', true, flock($free, LOCK_EX | LOCK_NB));
    flock($free, LOCK_UN);
    fclose($free);
    // zfs won't roll back: the action says so — deleted, and what helps
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1]));
    touch("$tmp/rollback.fail");
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: the rollback fails after the destroy — the action says it: deleted, partner_head with the one command that helps',
        [["zfs:$docs@{$s(3)}"], ['partner_head'], "$docs@{$s(2)}"], [$r['deleted'] ?? null, $keys($r), $r['failures'][0]['params']['target'] ?? null]);
    @unlink("$tmp/rollback.fail");
    // another tool's snapshot made in between: zfs would refuse the rollback, and that snapshot is never destroyed for it
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1]));
    file_put_contents("$tmp/made.txt", "$docs@autosnap_x\t999\t1700009999\n");
    $backs();
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: another tool\'s snapshot made right after the destroy — no rollback, partner_head_newer names it and the one to go back to',
        [["zfs:$docs@{$s(3)}"], ['partner_head_newer'], "$docs@autosnap_x", "$docs@{$s(2)}", ["zfs destroy $docs@{$s(3)}"]],
        [$r['deleted'] ?? null, $keys($r), $r['failures'][0]['params']['newer'] ?? null, $r['failures'][0]['params']['target'] ?? null, $backs()]);
    // the destroy itself fails: nothing is rolled back
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1]));
    file_put_contents("$tmp/fail.txt", $s(3) . "\n");
    $fx['calls']();
    $r = $one("$docs@{$s(3)}", ['partner_ok' => true]);
    same('partner copies: the destroy fails — the snapshot is still there, nothing rolled back', [[], []], [$r['deleted'] ?? null, array_values(preg_grep('/^zfs rollback /', $fx['calls']()))]);
    file_put_contents("$tmp/fail.txt", '');
    // an older one: the head is not touched
    $fx['set']($all);
    $fx['calls']();
    $r = $one("$docs@{$s(2)}", ['partner_ok' => true]);
    same('partner copies: one that is not the most recent — destroyed, no rollback', [["zfs:$docs@{$s(2)}"], ["zfs destroy $docs@{$s(2)}"]], [$r['deleted'] ?? null, $backs()]);
    // what the dialog says it frees: with the head going back, what the dataset holds beyond the one before — not the dry run's 0
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1]));
    snapshotScan(false);
    $prop(['written' => '0', 'readonly' => 'on', "written@{$s(2)}" => '335872']);
    $fx['calls']();
    $e = $act('estimate', ['ids' => ["zfs:$docs@{$s(3)}"]]);
    same('partner copies: the estimate for the newest of a copy — what lies beyond the one before it (free at once, the head goes back with it); no dry run of the destroy',
        [335872, 0, ["zfs get -H -p -o value written@{$s(2)} $docs"]], [$e['bytes'] ?? null, $e['failed'] ?? null, $fx['calls']()]);
    @unlink("$tmp/props.json");
    @unlink("$tmp/bookmarks.txt");
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1, "$docs@{$s(3)}" => 1]));
    snapshotScan(false);
    same('partner copies: … and now the one left is the last: partner_last', ['partner_last'], $keys($one("$docs@{$s(2)}", ['partner_ok' => true])));
    $fx['calls']();

    // ---- another tool's snapshot on the copy never counts (the second reader's F7): the door lists only the engine's to the sender
    $fx['set'](["$pics@autosnap_2026-12-04_daily" => '204'] + array_diff_key($all, ["$docs@{$s(1)}" => 1, "$docs@{$s(3)}" => 1]));
    $src = array_column(array_map(fn ($x) => ['id' => substr($x['id'], 4), 'src' => $x['src'] ?? []], snapshotScan(false)['zfs']['snapshots']), 'src', 'id');
    same('partner copies: the engine\'s only one beside another tool\'s snapshot — still the last (and the newest of the engine\'s); the other tool\'s goes one at a time',
        [['last', true], ['ok', null]], [[$src["$pics@{$s(3)}"]['del'] ?? null, $src["$pics@{$s(3)}"]['newest'] ?? null],
            [$src["$pics@autosnap_2026-12-04_daily"]['del'] ?? null, $src["$pics@autosnap_2026-12-04_daily"]['newest'] ?? null]]);
    same('partner copies: … partner_last for the engine\'s only one, whatever else lies there', ['partner_last'], $keys($one("$pics@{$s(3)}", ['partner_ok' => true])));
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1, "$docs@{$s(3)}" => 1]));

    // ---- a copy somebody mounted (a look into it by hand): never unmounted by her, whatever the request says
    $fx['set']($all);
    $GLOBALS['snapshotHost']['table'] = mountInfoParse("20 1 0:2 / / rw - rootfs rootfs rw\n36 20 0:50 / /mnt/addons/look ro - zfs $docs@{$s(1)} ro\n");
    $state = snapshotScan(false);
    $mounts = array_column($state['zfs']['snapshots'], 'mounts', 'id')["zfs:$docs@{$s(1)}"] ?? [];
    same('partner copies: a mounted one — her state knows the mount', ['/mnt/addons/look'], array_column($mounts, 'path'));
    $fx['calls']();
    $r = $act('delete', ['ids' => ["zfs:$docs@{$s(1)}"], 'unmount' => true, 'wake' => false, 'partner_ok' => true]);
    same('partner copies: … «unmount and delete» sent straight to the agent — mounted, nothing unmounted, nothing destroyed',
        [['mounted'], [], []], [$keys($r), $destroys(), array_values(preg_grep('/^(umount|nsenter) /', $fx['calls']()))]);
    unset($GLOBALS['snapshotHost']['table']);
    $fx['set'](array_diff_key($all, ["$docs@{$s(1)}" => 1, "$docs@{$s(3)}" => 1]));
    snapshotScan(false);

    // ---- everything else on a partner's copy stays refused; a leftover of an ended pair goes as before
    same('partner copies: renamed, held, released, noted — partner_copy as before', ['partner_copy', 'partner_copy', 'partner_copy'],
        [$act('rename', ['id' => "zfs:$docs@{$s(2)}", 'name' => 'mine', 'wake' => false])['problem'] ?? null, $act('hold', ['id' => "zfs:$docs@{$s(2)}", 'wake' => false])['problem'] ?? null,
         $act('release', ['id' => "zfs:$docs@{$s(2)}", 'wake' => false])['problem'] ?? null]);
    same('partner copies: a snapshot of hers on a partner\'s copy — partner_dataset as before', 'partner_dataset', $act('create', ['targets' => ["zfs:$docs"], 'name' => 'mine', 'wake' => false])['failures'][0]['key']
        ?? $act('create', ['targets' => ["zfs:$docs"], 'name' => 'mine', 'wake' => false])['problem'] ?? null);
    $r = $one("$left@{$s(1)}");
    same('partner copies: a leftover of an ended pair — one at a time without a tick, the last one too, as before', [["zfs:$left@{$s(1)}"], []], [$r['deleted'] ?? null, $keys($r)]);
    $fx['calls']();

    // ---- the one a partner's next transfer builds on (one of Mr. Backupsy's, not his newest)
    $r = $one("tank/photos@{$s(1)}");
    same('the shared one: without the page\'s note — partner_base with the partner\'s name, nothing destroyed', [['partner_base'], 'vault', []],
        [$keys($r), $r['failures'][0]['params']['partner'] ?? null, $destroys()]);
    same('the shared one: several at once never (it is Mr. Backupsy\'s)', ['bulk_not_mine', 'bulk_not_mine'],
        $keys($act('delete', ['ids' => ["zfs:tank/photos@{$s(1)}", "zfs:tank/films@{$s(1)}"], 'unmount' => false, 'wake' => false, 'partner_ok' => true])));
    $GLOBALS['snapshotEngine']['running'] = true;
    same('the shared one: Mr. Backupsy at work — engine_running first, whatever was confirmed', ['engine_running'], $keys($one("tank/photos@{$s(1)}", ['partner_ok' => true])));
    $GLOBALS['snapshotEngine']['running'] = false;
    same('the shared one: his newest stays, confirmed or not', ['engine_newest'], $keys($one("tank/photos@{$s(2)}", ['partner_ok' => true])));
    // what follows, asked by the dialog: the engine's bookmark of it (the same guid) or none
    file_put_contents("$tmp/get.txt", "401\n");
    $fx['calls']();
    $look = $act('base', ['id' => "zfs:tank/photos@{$s(1)}"]);
    same('the shared one: the look — the bookmark is this snapshot (its guid): the next transfer goes on from it', [true, [['name' => 'vault', 'bookmark' => true]]], [$look['ok'] ?? null, $look['partners'] ?? null]);
    same('the shared one: … asked of this server\'s own bookmark, nothing else', ["zfs get -H -p -o value guid tank/photos#uso-partner-$id"], $fx['calls']());
    file_put_contents("$tmp/get.txt", "999\n");
    same('the shared one: the look — a bookmark of another snapshot is none', [['name' => 'vault', 'bookmark' => false]], $act('base', ['id' => "zfs:tank/photos@{$s(1)}"])['partners'] ?? null);
    same('the shared one: the look — one no partner builds on: no partner named', [], $act('base', ['id' => "zfs:tank/films@{$s(1)}"])['partners'] ?? null);
    same('the shared one: the look — another one under that name than the page showed: snapshot_other', 'snapshot_other',
        $act('base', ['id' => "zfs:tank/photos@{$s(1)}", 'seen' => ["zfs:tank/photos@{$s(1)}" => '7']])['problem'] ?? null);
    $GLOBALS['snapshot'] = null;
    @unlink(deskFile('snapshot'));
    same('the shared one: the look — her state is older than the snapshot (made since her last look): looked up once, then answered', [['name' => 'vault', 'bookmark' => false]],
        $act('base', ['id' => "zfs:tank/photos@{$s(1)}"])['partners'] ?? null);
    same('the shared one: the look — one that isn\'t there: snapshot_gone', 'snapshot_gone', $act('base', ['id' => 'zfs:tank/photos@uso-backup-20200101-0100'])['problem'] ?? null);
    @unlink("$tmp/get.txt");
    $fx['calls']();
    $r = $one("tank/photos@{$s(1)}", ['partner_ok' => true]);
    same('the shared one: after the note — destroyed, one at a time', [["zfs:tank/photos@{$s(1)}"], [], ["zfs destroy tank/photos@{$s(1)}"]], [$r['deleted'] ?? null, $keys($r), $destroys()]);
    $GLOBALS['snapshotEngine']['hired'] = false;
    same('the shared one: Mr. Backupsy let go — no transfer comes, no mark', null,
        array_column(array_map(fn ($x) => ['id' => $x['id'], 'shared' => $x['src']['shared'] ?? null], snapshotScan(false)['zfs']['snapshots']), 'shared', 'id')["zfs:tank/films@{$s(1)}"] ?? null);

    // ---- every new refusal has its words in all five languages, with the placeholders of the English one
    $en = json_decode((string) file_get_contents(OFFICE_WEB . '/desks/snapshot/lang/en.json'), true);
    foreach (['partner_copy', 'partner_last', 'partner_transfer', 'partner_base', 'partner_ticket', 'partner_changed', 'partner_writable', 'partner_unread', 'partner_bookmark', 'partner_head', 'partner_head_newer'] as $k) {
        check("partner copies: errors.$k has its text", is_string($en["errors.$k"] ?? null) && str_contains($en["errors.$k"], '{name}') && str_contains($en["errors.$k"], '{partner}'));
    }
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $t = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/snapshot/lang/$l.json"), true);
        same("partner copies: $l — the four that leave a copy as it is each say the command that helps", [true, true, true, true],
            [str_contains($t['errors.partner_changed'] ?? '', 'zfs rollback {name}'), str_contains($t['errors.partner_writable'] ?? '', 'zfs set readonly=on {copy}'),
             str_contains($t['errors.partner_head'] ?? '', 'zfs rollback {target}'), (bool) preg_match('/zfs destroy \{newer\}.*zfs rollback \{target\}/', $t['errors.partner_head_newer'] ?? '')]);
    }
    $fx['done']();
}
