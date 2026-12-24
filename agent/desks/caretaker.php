<?php
declare(strict_types=1);

/*
 * The Caretaker — looks after the house itself.
 *
 * Every desk can tell what it needs from the server (desk(..., ['checks' =>
 * …]), see finding() in lib/house.php). The caretaker collects all of that,
 * adds what the office as a whole needs or benefits from, and tells the user
 * what is missing and what is left to do by hand. He only reads — except
 * naming the office's entry in Unraid (⋯ → "Entry in Unraid"); whether a
 * newer release is out he asks GitHub (lib/officeupdate.php), Unraid's
 * plugin manager does the update.
 *
 * What turns red ("still to do") is also told to Unraid's notifications,
 * once, after it has stayed red for a while (see "Reports to Unraid" below);
 * so it reaches the user without a browser, he walks through the house every
 * 30 minutes on his own.
 *
 * Recommendations and notes the user already knows about can be put aside
 * («I know, thanks», see "Noted" below) — kept on the server, so his picture
 * and the Dashboard tile turn green too. Musts can't.
 */

const CARETAKER_UNRAID_MIN    = '6.12';
// a new character for everyone (2026-11-16, the owner: «eine einmalige Nachricht vom Teamchef … nur 1x, nach einem Update,
// falls jemand das Plugin schon hatte»): desk id => the last released version in which he was NOT there for everyone.
// An office that ran that version (or an older one) here and now runs a newer one is told once — caretakerNewcomersStart()
const CARETAKER_NEWCOMERS     = ['fanboy' => '1.94.1', 'hippocrash' => '2.0.4'];     // 1.94.1 (2026-11-20, the /run fix) went out without him too
const CARETAKER_TOUR_EVERY    = 1800;      // without a browser (it asks every 5 minutes while open): a tour every 30 minutes …
const CARETAKER_TOUR_AFTER    = 600;       // … but not in the first 10 minutes after the agent started (the array settles)
const CARETAKER_NOTIFY_SETTLE = 1800;      // something new to do is told once it has stayed red this long (not a passing state)
const CARETAKER_CRON_RETRY    = 600;       // a missing cron line: update_cron at most every 10 minutes
const CARETAKER_WATCH_CRON    = '/boot/config/plugins/' . OFFICE_PLUGIN . '/agent-watch.cron';   // written by scripts/agent.sh
const CARETAKER_ACK_SIG       = '/^[a-z0-9_-]{1,40}:[a-z0-9_]{1,60}:[0-9a-f]{16}$/';   // desk:id:hash, see caretakerAckSig()
const CARETAKER_ACK_DRIFT     = ['days', 'size', 'knocked', 'nm', 'minutes'];    // params that change by themselves (an age, a size, a knock, a percent, a silence) — not a new situation
// params naming things with a size beside each («appdata (cache, 12 GB)»): only the names count (the truth review O11)
const CARETAKER_ACK_NAMES     = ['cleanup:snap_only' => ['shares']];
const CARETAKER_ACK_KEEP      = 30 * 86400;          // a noted point that hasn't turned up for this long is forgotten
const CARETAKER_ACK_SEEN      = 86400;               // "still there" is written down at most once a day
const CARETAKER_PROM_ASK      = 300;                 // Prometheus is asked at most this often (the page refreshes every 5 minutes)
// Unraid's own API (7.2+): a node service on a Unix socket; its notification bell and parts of Unraid's web UI need it
const CARETAKER_API_RC        = '/etc/rc.d/rc.unraid-api';      // there: the API belongs to this Unraid
const CARETAKER_API_SOCK      = '/var/run/unraid-api.sock';
const CARETAKER_API_WAIT_MS   = 2000;                // it answers in 0.5–3 ms; nothing within 2 s is no answer
const CARETAKER_API_QUERY     = '{"query":"{ isSSOEnabled }"}';    // a question the API answers without a key (the login page asks it)

// partner offices (agent/lib/partner.php): pairing, cards, the mutual watch — the door is agent/partner-door.php
require_once dirname(__DIR__) . '/lib/partner.php';
require_once __DIR__ . '/caretaker-autoupdate.php';      // «Update automatically» (its constants used below)

desk('caretaker', [
    'start'   => function () { caretakerNewcomersStart(); caretakerScan(); },
    'tick'    => fn () => caretakerTick(),
    'actions' => [
        'refresh'       => fn (array $r) => ['ok' => true, 'state' => caretakerScan()],
        'office_check'  => fn (array $r) => ['ok' => true, 'state' => caretakerScan(true)],
        // «Update automatically» (caretaker-autoupdate.php): the switch, its hour, «tell me afterwards»
        'autoupdate_set' => fn (array $r) => caretakerAutoUpdateSet($r),
        'menu_name'     => fn (array $r) => caretakerMenuName(is_string($r['name'] ?? null) ? $r['name'] : '', textField($r, 'place')),
        'notify_set'    => fn (array $r) => caretakerNotifySet($r['on'] ?? null),
        // the notification centre (lib/notifycenter.php): its part of his page, the settings, «Still bis …», a test
        'notify_part'   => fn (array $r) => ['ok' => true, 'state' => officeNotifyPublic()],
        'notify_save'   => fn (array $r) => caretakerNotifyDone(officeNotifySave($r), 'saved'),
        'notify_silent' => fn (array $r) => caretakerNotifyDone(officeNotifySilent($r['until'] ?? null), 'silent'),
        'notify_test'   => fn (array $r) => officeNotifyTest($r['level'] ?? null) + ['part' => officeNotifyPublic()],
        // Unraid's standard shares (system) on the user's click — only those missing and never there (lib/firsthome.php)
        'shares_make'   => fn (array $r) => caretakerSharesMake(idList($r, 'shares')),
        'ack'           => fn (array $r) => caretakerAck($r['sig'] ?? null, true),
        // the card «New in the office: …» put away for good (caretakerNewcomersStart())
        'newcomer_away' => fn (array $r) => caretakerNewcomerAway(textField($r, 'desk')),
        'unack'         => fn (array $r) => caretakerAck($r['sig'] ?? null, false),
        // the pairing (since 1.60 the Team Lead only pairs: the levels in Mr. Backupsy's setup say what goes, the door
        // takes any unit up to the quota); after each of them his cards anew at once (caretakerPartnerDone())
        'partner_add'    => fn (array $r) => caretakerPartnerDone(partner_add($r)),
        'partner_accept' => fn (array $r) => caretakerPartnerDone(partner_accept($r)),
        'partner_finish' => fn (array $r) => caretakerPartnerDone(partner_finish($r)),
        'partner_end'    => fn (array $r) => caretakerPartnerDone(partner_end($r)),
        'partner_replace' => fn (array $r) => caretakerPartnerDone(partner_replace($r)),    // a pair left over from an earlier pairing
        'partner_state'  => fn (array $r) => partner_state($r),
        'partner_ping'   => fn (array $r) => caretakerPartnerDone(partner_ping($r)),
        // «Change the address…» (2026-10-23): try (a job looks), save; the page's looks at the try only read RAM — no rescan
        'partner_address' => fn (array $r) => optText($r, 'step', 'look') === 'look' ? partner_address($r) : caretakerPartnerDone(partner_address($r)),
        'partner_line_remove' => fn (array $r) => caretakerPartnerLineRemove($r),
        // what I keep of a partner's (2026-10-28): the space changed after pairing, the door's earlier copies let go — looks only read
        'partner_quota'        => fn (array $r) => optText($r, 'step', 'look') === 'look' ? partner_quota($r) : caretakerPartnerDone(partner_quota($r)),
        'partner_aside_letgo'  => fn (array $r) => optText($r, 'step', 'look') === 'look' ? partner_aside_letgo($r) : caretakerPartnerDone(partner_aside_letgo($r)),
        // restore tickets (stage 3): a gone server's copies handed to a new server
        'partner_ticket_start'  => fn (array $r) => partner_ticket_start($r),
        'partner_ticket_make'   => fn (array $r) => partner_ticket_make($r),
        'partner_ticket_finish' => fn (array $r) => partner_ticket_finish($r),
        'partner_ticket_end'    => fn (array $r) => partner_ticket_end($r),
        // the USO network underneath the pairing (agent/lib/usonet.php): join (the key a secret, through RAM), leave, a look
        'usonet_join'   => fn (array $r) => caretakerPartnerDone(usonet_join($r)),
        'usonet_leave'  => fn (array $r) => caretakerPartnerDone(usonet_leave($r)),
        'usonet_look'   => fn (array $r) => ['ok' => true, 'usonet' => usonetPublic()],
    ],
    'jobs'    => ['partner-ping' => fn (array $args) => caretakerPartnerWatch(),
                  'partner-look' => fn (array $args) => partnerLookJob((string) ($args[0] ?? '')),      // «Ask now» (one pair)
                  'partner-address' => fn (array $args) => partnerAddressJob((string) ($args[0] ?? '')),   // «Change the address…»: the look, then stored
                  'usonet-join'  => fn (array $args) => usonetJoinJob(),
                  'usonet-leave' => fn (array $args) => usonetLeaveJob(),
                  'usonet-fetch' => fn (array $args) => usonetFetchJob(),
                  // the office's reports: where they stand, asked in the background, news told (lib/report.php, 2026-11-22)
                  'report-watch' => fn (array $args) => reportWatchJob(),
                  // «Update automatically»: Unraid's plugin check + update, through atd (caretaker-autoupdate.php)
                  CT_AU_JOB      => fn (array $args) => caretakerAutoUpdateJob()],
    'checks'  => fn () => caretakerChecks(),
    'metrics' => fn (): array => caretakerMetrics(readJson(deskFile('caretaker')), staffHired()),
]);

function caretakerScan(bool $checkUpdate = false): array
{
    $office = officeUpdateInfo($checkUpdate);
    // the running release's day and the last releases' notes, from the .plg on the flash (never GitHub)
    ['day' => $office['day'], 'notes' => $office['notes']] = officeReleaseInfo();
    $office['auto'] = caretakerAutoUpdatePublic();
    $t0 = microtime(true);
    $checks = [];
    $staff = [];
    $hired = staffHired();
    foreach (desks() as $id => $desk) {
        // whom to hire: every desk that isn't working here yet says whether it would fit
        if ($desk['fit']) {
            try {
                $staff[$id] = ['hired' => in_array($id, $hired, true)] + ($desk['fit'])();
            } catch (Throwable $e) {
                logLine("$id: fit failed: " . $e->getMessage());
                $staff[$id] = ['hired' => in_array($id, $hired, true)] + fit(false, 'unknown', ['detail' => $e->getMessage()]);
            }
        }
        // what the office needs: only from those who work here
        if (!$desk['checks'] || !in_array($id, $hired, true)) {
            continue;
        }
        try {
            $checks[$id] = array_values(($desk['checks'])());
        } catch (Throwable $e) {
            logLine("$id: checks failed: " . $e->getMessage());
            $checks[$id] = [finding('checks_failed', 'hint', null, ['detail' => $e->getMessage()])];
        }
    }
    try {
        $notify = caretakerNotifyEvaluate($checks);
    } catch (Throwable $e) {
        logLine('Caretaker: reporting to Unraid failed: ' . $e->getMessage());
        $notify = readJson(caretakerNotifyFile()) ?? [];
    }
    try {
        $checks = caretakerAckApply($checks);       // every finding gets its sig, the noted ones "acked"
    } catch (Throwable $e) {
        logLine('Caretaker: reading what was noted failed: ' . $e->getMessage());
    }
    $state = [
        'time'        => time(),
        'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
        'checks'      => $checks,
        'staff'       => $staff,
        'office'      => $office,
        'hired'       => $hired,
        'notify'      => caretakerNotifyPublic($notify),
        'partners'    => caretakerPartners(),
        'usonet'      => caretakerUsonet(),
        'newcomers'   => caretakerNewcomersOpen($hired),
    ];
    writeAtomic(deskFile('caretaker'), jsonEncode($state));
    $GLOBALS['ctLastScan'] = time();
    return $state;
}

/**
 * The office panel's day and notes come from the .plg on the flash. An update writes it a few seconds after it
 * restarted the agent, so the start's look read the old one; once a minute the stamp is compared with the one the
 * last look read, and a changed .plg means a look anew now (not at the next tour, up to 30 minutes later).
 *
 * @param ?callable $scan  tests: instead of caretakerScan()
 */
function caretakerPlgFollow(?callable $scan = null): bool
{
    $seen = $GLOBALS['officePlgSeen'] ?? null;
    if ($seen === null || officePlgStamp() === $seen) {
        return false;
    }
    $GLOBALS['ctLastScan'] = time();
    try {
        ($scan ?? 'caretakerScan')();
    } catch (Throwable $e) {
        $GLOBALS['officePlgSeen'] = officePlgStamp();          // not again every minute
        logLine('Caretaker: the office panel anew after a new .plg failed: ' . $e->getMessage());
    }
    return true;
}

/**
 * Every ~150 ms — so nearly always just a comparison. Once a minute it looks
 * whether a tour is due: when nobody had the page open for 30 minutes (the
 * page asks for one every 5 minutes), he walks through the house himself.
 * The tour runs here in the agent, like the page's: the desks answer from
 * what they already know (a few dozen ms); in a process of its own every
 * desk would have to read the whole server again (Ms. Dustdevil's full scan).
 */
function caretakerTick(): void
{
    $now = time();
    // the door (a first knock of a pair) or the mutual watch's job left a marker: his cards anew now, not at the next tour
    if (partnerRescanDue()) {
        $GLOBALS['ctLastScan'] = $now;
        try {
            caretakerScan();
        } catch (Throwable $e) {
            logLine('Partner offices: the cards anew after a pairing failed: ' . $e->getMessage());
        }
    }
    caretakerUsonetFollow($now);        // the USO network's card in his kept state follows the network (every 5 s, RAM only)
    if ($now < ($GLOBALS['ctNextLook'] ?? 0)) {
        return;
    }
    $GLOBALS['ctNextLook'] = $now + 60;
    try {
        caretakerLetGoTick();           // a desk let go: what it left cleared away (agent/lib/letgo.php)
        caretakerLetGoRetry($now);      // … and Mr. Restori's places that couldn't go, tried again (hourly)
    } catch (Throwable $e) {
        logLine('Let go: ' . $e->getMessage());
    }
    caretakerWatchCron($now);
    caretakerPartnerTick($now);
    caretakerReportTick($now);
    usonetTick($now);           // the USO network: a newer pinned helper fetched when usonet.sh asks for it
    caretakerPlgFollow();       // a new .plg on the flash (an update writes it after the agent's restart): his panel anew
    try {
        caretakerAutoUpdateTick($now);      // «Update automatically»: told what finished; at its hour, today's one try
    } catch (Throwable $e) {
        logLine('Caretaker: automatic update: ' . $e->getMessage());
    }
    if ($now - clockPast((int) ($GLOBALS['started'] ?? 0), $now) >= CARETAKER_TOUR_AFTER && $now - clockPast((int) ($GLOBALS['ctLastScan'] ?? 0), $now) >= CARETAKER_TOUR_EVERY) {
        $GLOBALS['ctLastScan'] = $now;          // a tour that fails isn't tried again every minute
        caretakerScan();
    }
}

/**
 * He hires and lets go — and clears away what a desk let go left (agent/lib/letgo.php): once a minute the staff list's
 * stamp (one stat); at his first look after the agent's start and whenever it changed, a sweep; a desk that was at work
 * then is looked at again every minute (quietly) until it is cleared. He never notes a let-go himself: a desk gone from
 * the list says nothing about why (a list replaced or brought back) — only office.fire does (src/staff.php,
 * officeLetGoNote()). Mr. Restori seen going from let go to hired: the click beside his journals and his let-go job's
 * state go (officeAsidesHiredAgain()). True when he swept. $file, $sweep, $data: the tests'.
 */
function caretakerLetGoTick(?string $file = null, ?callable $sweep = null, ?string $data = null): bool
{
    $file ??= $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $file);
    $st = @stat($file);
    $stamp = $st ? "{$st['ino']}.{$st['size']}.{$st['mtime']}" : 'none';
    $changed = $stamp !== ($GLOBALS['ctLetGoStamp'] ?? null);
    if (!$changed && !($GLOBALS['ctLetGoPending'] ?? [])) {
        return false;
    }
    $GLOBALS['ctLetGoStamp'] = $stamp;
    if ($st === false) {
        // no staff list at all: nobody was ever hired here (a fresh office) — nothing to sweep, nothing to say
        $GLOBALS['ctLetGoPending'] = [];
        return false;
    }
    if ($changed) {
        $hired = letGoStaffHired($file);
        $was = $GLOBALS['ctLetGoHired'] ?? null;
        $restore = rtrim($data ?? DATA_DIR, '/') . '/restore';
        if ($hired !== null && is_array($was) && !in_array('restore', $was, true) && in_array('restore', $hired, true)) {
            officeAsidesHiredAgain($restore);          // hired anew: an earlier let-go's click and state go (the web side's hire does it too)
        }
        if ($hired !== null) {
            $GLOBALS['ctLetGoHired'] = $hired;
        }
    }
    $r = ($sweep ?? 'letGoSweep')(['staff' => $file, 'quiet' => !$changed]);
    $GLOBALS['ctLetGoPending'] = array_keys(array_filter((array) $r, fn ($x): bool => is_array($x) && ($x['busy'] ?? null) !== null));
    return true;
}

const CARETAKER_LETGO_RETRY = 3600;      // s: whether Mr. Restori's set-asides that couldn't go are due again, looked at this often

/**
 * Mr. Restori let go, and his journals still there (his let-go's job keeps them while something they name couldn't go —
 * a dataset zfs refused, a file that stayed, a pool zfs didn't answer for; or the job never started): his job started
 * again (officeAsidesLetGo(), lib/leftovers.php, `--retry`) — on his round, looked at every CARETAKER_LETGO_RETRY (1.99.8:
 * before, only at the agent's next start or the staff list's next change), started only when a retry is due
 * (officeAsidesRetryDue(): what stayed not tried today yet — once a day, at most LEFTOVER_LETGO_TRIES days; a sleeping
 * disk may wake, the owner: a let-go needs the disks). The first look an hour after the agent's start (the start's own sweep starts it then).
 * Its log line once a day at most while nothing changes: the day's first try speaks, the others ask the job to be quiet
 * (it still says what went). Nothing on a staff list not read cleanly. True when it started the job. $start (given again,
 * quiet), $staff, $data, $due: the tests'.
 */
function caretakerLetGoRetry(int $now, ?callable $start = null, ?string $staff = null, ?string $data = null, ?callable $due = null): bool
{
    if (!isset($GLOBALS['ctLetGoRetryAt'])) {
        $GLOBALS['ctLetGoRetryAt'] = $now + CARETAKER_LETGO_RETRY;
        return false;
    }
    if ($now < $GLOBALS['ctLetGoRetryAt']) {
        return false;
    }
    $GLOBALS['ctLetGoRetryAt'] = $now + CARETAKER_LETGO_RETRY;
    $hired = letGoStaffHired($staff);
    if ($hired === null || in_array('restore', $hired, true) || !letGoDataPaths('restore', $data)
        || !($due ?? fn (string $restore, int $t): bool => officeAsidesLetGoHere($staff, $restore) && officeAsidesRetryDue($restore, $t))(rtrim($data ?? DATA_DIR, '/') . '/restore', $now)) {
        return false;
    }
    $day = date('Ymd', $now);
    $quiet = ($GLOBALS['ctLetGoRetryDay'] ?? '') === $day;
    $GLOBALS['ctLetGoRetryDay'] = $day;
    $start !== null ? $start(true, $quiet) : officeAsidesLetGo(null, null, true, $quiet);
    return true;
}

/**
 * The office's cron lines — the look at the agent (agent-watch.cron, written
 * by scripts/agent.sh: every 5 minutes job.sh watch) and the schedules
 * (OFFICE_CRON) — are in root's crontab. Unraid copies plugins' cron files
 * into /etc/cron.d/root only when someone runs update_cron, and only for
 * plugins listed in /var/log/plugins/*.plg — during a fresh `plugin install`
 * that link appears only after the install script (which starts the agent)
 * ended, so agent.sh's update_cron skips the office's files then. A plugin
 * update or a boot (plugins registered before the array starts) are not
 * affected. So the caretaker looks every minute (two small
 * files, both in RAM: the flash's page cache and /etc) and runs update_cron
 * once a line is missing and the plugin is registered — at most every
 * CARETAKER_CRON_RETRY, should a line stay missing for another reason.
 *
 * @param array{files?:list<string>, crontab?:string, plg?:string, apply?:callable} $h  stand-ins (tests)
 * @return bool  whether update_cron ran
 */
function caretakerWatchCron(int $now, array $h = []): bool
{
    $plg = $h['plg'] ?? '/var/log/plugins/' . OFFICE_PLUGIN . '.plg';
    if ($now - clockPast((int) ($GLOBALS['ctCronApplied'] ?? 0), $now) < CARETAKER_CRON_RETRY || !is_link($plg) && !is_file($plg)) {
        return false;
    }
    $have = (string) @file_get_contents($h['crontab'] ?? '/etc/cron.d/root');
    $missing = false;
    foreach ($h['files'] ?? [CARETAKER_WATCH_CRON, OFFICE_CRON] as $file) {
        if (is_link($file) || !is_file($file)) {
            continue;
        }
        foreach (preg_split('/\R/', (string) @file_get_contents($file)) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#' && !str_contains($have, $line)) {
                $missing = true;
                break 2;
            }
        }
    }
    if (!$missing) {
        return false;
    }
    $GLOBALS['ctCronApplied'] = $now;
    try {
        ($h['apply'] ?? fn () => run(['/bin/bash', '/usr/local/sbin/update_cron'], 30))();   // its first line is no shebang
        logLine('Caretaker: the office\'s cron lines are in the crontab again');
    } catch (Throwable $e) {
        logLine('Caretaker: update_cron failed: ' . $e->getMessage());
    }
    return true;
}

// ===================================================================== reports to Unraid

/*
 * When something "still to do" turns up (a required finding of a desk that
 * works here, known to be missing — "couldn't check" doesn't count), he tells
 * Unraid's notifications: once, as a warning (something to set up, nothing is
 * lost right now — alerts are the backup engine's, for failed runs), after it
 * has stayed red for CARETAKER_NOTIFY_SETTLE (no passing states: the array
 * starting, Docker restarting, a desk just hired), all that is new in one
 * notification. Solved, it is forgotten — back again, it is told again. No
 * "all clear". Switched off on his page, nothing is told; what turned red
 * meanwhile counts as told, so switching on brings no backlog.
 * State: data/caretaker/notify.json.
 */

function caretakerNotifyFile(): string
{
    return DATA_DIR . '/caretaker/notify.json';
}

/**
 * The red findings right now (the scan only asks desks that work here), each
 * under a key that stays the same while it is the same thing: desk, id and
 * what it is about (a container, a share, a path) — not counts or modes.
 *
 * @param array<string, list<array>> $checks  desk => findings, as caretakerScan() collects them
 * @return array<string, array{desk:string, id:string, params:array}>
 */
function caretakerRed(array $checks): array
{
    $red = [];
    foreach ($checks as $desk => $list) {
        foreach ((array) $list as $f) {
            if (($f['level'] ?? '') !== 'required' || ($f['ok'] ?? null) !== false) {
                continue;
            }
            $p = (array) ($f['params'] ?? []);
            $about = $p['name'] ?? $p['share'] ?? $p['path'] ?? '';
            $red[$desk . ':' . $f['id'] . ':' . (is_scalar($about) ? (string) $about : '')] = ['desk' => (string) $desk, 'id' => (string) $f['id'], 'params' => $p];
        }
    }
    return $red;
}

/**
 * One step: what was being followed (key => since, told, desk, id, params)
 * and what is red now → what to follow from now on, and what to tell now.
 * «Red since» a time in the future (the clock was ahead then): it has waited long enough.
 *
 * @return array{0: array<string, array>, 1: list<array>}
 */
function caretakerNotifyStep(array $tracked, array $red, int $now, bool $on, int $settle = CARETAKER_NOTIFY_SETTLE): array
{
    $next = [];
    $tell = [];
    foreach ($red as $key => $f) {
        $old = is_array($tracked[$key] ?? null) ? $tracked[$key] : [];
        $since = (int) ($old['since'] ?? $now);
        $ahead = clockPast($since, $now) === 0;
        $t = ['since' => $ahead ? $now : $since, 'told' => isset($old['told']) ? (int) $old['told'] : null] + $f
           + (is_int($old['tries'] ?? null) ? ['tries' => $old['tries']] : []);
        if ($t['told'] === null && ($ahead || $now - $t['since'] >= $settle)) {
            $t['told'] = $now;
            if ($on) {
                $tell[] = $t;
            }
        }
        $next[$key] = $t;
    }
    return [$next, $tell];
}

/**
 * After every tour: follows the red findings and tells Unraid what is new. Not taken by Unraid (its script failed or hung):
 * not told — the next tour tries again, OFFICE_NOTIFY_TRIES times in all (`tries`).
 * $file, $now and $lang are there for the tests.
 */
function caretakerNotifyEvaluate(array $checks, ?string $file = null, ?int $now = null, ?string $lang = null): array
{
    $real = $file === null;                 // a test's copy stays out of the agent's log
    $file ??= caretakerNotifyFile();
    $now ??= time();
    $old = readJson($file) ?? [];
    $data = $old + ['on' => true, 'red' => [], 'last' => null];
    // 1.68: whether and how it goes is the notification centre's (lib/notifycenter.php) — `on` stays for an older version
    [$data['red'], $tell] = caretakerNotifyStep((array) $data['red'], caretakerRed($checks), $now, true);
    if ($tell) {
        $sent = caretakerNotifySend($tell, $lang ?? officeNotifyLang());
        foreach ($data['red'] as $key => $t) {
            if ($t['told'] !== $now || isset($old['red'][$key]['told'])) {
                continue;                                     // not among those of this tour
            }
            $tries = (int) ($t['tries'] ?? 0) + 1;
            unset($data['red'][$key]['tries']);
            if (!$sent && $tries < OFFICE_NOTIFY_TRIES) {
                $data['red'][$key] = ['told' => null, 'tries' => $tries] + $data['red'][$key];
            }
        }
        $data['last'] = ['time' => $now, 'sent' => $sent,
                         'items' => array_map(fn ($t) => ['desk' => $t['desk'], 'id' => $t['id'], 'params' => $t['params']], $tell)];
        if ($real) {
            logLine('Caretaker: ' . ($sent ? 'told' : 'could not tell') . " Unraid's notifications about " . count($tell) . ' new thing(s) to do: '
                . implode(', ', array_map(fn ($t) => "{$t['desk']}.{$t['id']}", $tell)));
        }
    }
    if ($data !== $old) {
        caretakerWrite($file, $data);
    }
    return $data;
}

/** At most so many things in a notification's long text, then «… and N more» (his page lists them all) */
const CARETAKER_NOTIFY_LIST = 10;

/**
 * One notification for everything new: the short list in the bell, each with what to do in the long text — one item
 * per line, its «how» indented under it, a blank line between items when they have one (mail-layout, 2026-10-09)
 */
function caretakerNotifySend(array $items, string $lang): bool
{
    $titles = [];
    $lines = [];
    $hows = false;
    foreach ($items as $f) {
        $who = officeNotifyText($f['desk'], 'name', [], $lang) ?: $f['desk'];
        $what = officeNotifyText($f['desk'], "check.{$f['id']}", $f['params'], $lang) ?: $f['id'];
        $how = officeNotifyText($f['desk'], "check.{$f['id']}_how", $f['params'], $lang);
        $titles[] = "$who — $what";
        if (count($lines) < CARETAKER_NOTIFY_LIST) {
            $lines[] = "• $who — $what" . ($how !== '' ? "\n  $how" : '');
            $hows = $hows || $how !== '';
        }
    }
    $n = count($items);
    $list = implode('; ', array_slice($titles, 0, 3)) . ($n > 3 ? ' ' . officeNotifyText('caretaker', 'notify.more', ['n' => $n - 3], $lang) : '');
    $body = implode($hows ? "\n\n" : "\n", $lines)
          . ($n > count($lines) ? "\n" . officeNotifyText('caretaker', 'notify.more', ['n' => $n - count($lines)], $lang) : '');
    return officeNotify(
        officeNotifyText('caretaker', 'notify.subject', ['n' => $n], $lang),
        officeNotifyText('caretaker', 'notify.description', ['list' => $list], $lang),
        'warning',
        $body . "\n\n" . officeNotifyText('caretaker', 'notify.footer', [], $lang),
        officeNotifyLink('#/caretaker/todo'),
        'caretaker',
        'todo',
    );
}

// ===================================================================== a new character: told once after an update

/*
 * data/caretaker/newcomers.json — what he told about whom (only the agent writes it; unknown keys kept):
 *   {"v": 1, "desks": {"<id>": {"told": <time>|null, "from": "<version>", "sent": bool, "away": <time>|null,
 *                                "why": "hired"|"put_away"|"hired_before"}}}
 * An entry is never removed: whatever it says, nobody is told about that desk again (a restart, a later update, a
 * downgrade and back — the older office keeps the file as it is). Only a data folder brought back from before the
 * entry existed lacks it: then that office is told once more, unless he is hired there.
 */
function caretakerNewcomersFile(?string $dir = null): string
{
    return ($dir ?? DATA_DIR) . '/caretaker/newcomers.json';
}

/** The file's entries in exactly their shape (anything else: left out here, kept in the file) */
function caretakerNewcomersRead(?string $dir = null): array
{
    $out = [];
    foreach ((array) ((readJson(caretakerNewcomersFile($dir)) ?? [])['desks'] ?? []) as $id => $e) {
        if (is_string($id) && preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $id) && is_array($e)) {
            $out[$id] = $e;
        }
    }
    return $out;
}

/** One entry written (the others and keys this office doesn't know kept) */
function caretakerNewcomerKeep(string $id, array $entry, ?string $dir = null): void
{
    $file = readJson(caretakerNewcomersFile($dir)) ?? [];
    $desks = is_array($file['desks'] ?? null) ? $file['desks'] : [];
    $desks[$id] = $entry + (is_array($desks[$id] ?? null) ? $desks[$id] : []);
    caretakerWrite(caretakerNewcomersFile($dir), ['v' => 1, 'desks' => $desks] + $file);
}

/**
 * At his start (after the data folder's version step, lib/migrate.php): for each newcomer not in the file — this office
 * newer than the last version without him, and the data folder's history (office.json updated_from) shows that version or
 * an older one ran here — told once: the entry first, then ONE notification of the lowest level through the centre's
 * gate (his own: the user's settings for the Team Lead apply). A fresh install has no such history: never told (the
 * newcomer is simply among those to hire). Already hired (he was hired before, e.g. behind his old switch): nothing told,
 * the entry says so. Returns the ids told now.
 *
 * @return list<string>
 */
function caretakerNewcomersStart(?string $dir = null, string $version = AGENT_VERSION, ?int $now = null): array
{
    $now ??= time();
    $known = caretakerNewcomersRead($dir);
    $history = array_column(officeMarkRead($dir)['updated_from'] ?? [], 'version');
    $told = [];
    foreach (CARETAKER_NEWCOMERS as $id => $before) {
        if (isset($known[$id]) || !isset(desks()[$id]) || version_compare($version, $before, '<=')) {
            continue;
        }
        $was = array_values(array_filter($history, fn ($v) => version_compare($v, $before, '<=')));
        if (!$was) {
            continue;                   // no office here before him (a fresh install, or one that came after him)
        }
        $from = $was[count($was) - 1];
        if (in_array($id, staffHired($dir === null ? null : "$dir/office/staff.json"), true)) {
            caretakerNewcomerKeep($id, ['told' => null, 'from' => $from, 'sent' => false, 'away' => $now, 'why' => 'hired_before'], $dir);
            continue;
        }
        caretakerNewcomerKeep($id, ['told' => $now, 'from' => $from, 'sent' => false, 'away' => null], $dir);
        $lang = officeNotifyLang();
        $name = officeNotifyText($id, 'name', [], $lang) ?: $id;
        $sent = officeNotify(
            officeNotifyText('caretaker', 'newcomer.title', ['name' => $name], $lang),
            officeNotifyText('caretaker', "newcomer.$id", ['name' => $name], $lang),
            'normal',
            '',
            officeNotifyLink('#/caretaker/team'),
            'caretaker',
            'newcomer',
        );
        caretakerNewcomerKeep($id, ['sent' => $sent], $dir);
        logLine("Caretaker: a new colleague for everyone since $from — $id introduced once (" . ($sent ? 'a notification went to the gate' : 'no notification could be sent') . ')');
        $told[] = $id;
    }
    return $told;
}

/**
 * The cards still to show: told, not put away, not hired. One hired now: put away for good (he stays away when let go
 * later). [{id, since}]
 *
 * @return list<array{id: string, since: int}>
 */
function caretakerNewcomersOpen(array $hired, ?string $dir = null, ?int $now = null): array
{
    $open = [];
    foreach (caretakerNewcomersRead($dir) as $id => $e) {
        if (!is_int($e['told'] ?? null) || ($e['away'] ?? null) !== null || !isset(CARETAKER_NEWCOMERS[$id])) {
            continue;
        }
        if (in_array($id, $hired, true)) {
            caretakerNewcomerKeep($id, ['away' => $now ?? time(), 'why' => 'hired'], $dir);
            continue;
        }
        $open[] = ['id' => $id, 'since' => $e['told']];
    }
    return $open;
}

/** «Put away»: the card of $id gone for good */
function caretakerNewcomerAway(string $id): array
{
    $e = caretakerNewcomersRead()[$id] ?? null;
    if (!is_array($e) || !is_int($e['told'] ?? null)) {
        throw new Problem('bad_request');
    }
    if (($e['away'] ?? null) === null) {
        caretakerNewcomerKeep($id, ['away' => time(), 'why' => 'put_away']);
    }
    return ['ok' => true, 'state' => caretakerScan()];
}

/** A file of his own in data/caretaker (notify.json, acks.json) */
function caretakerWrite(string $file, array $data): void
{
    if (!is_dir(dirname($file))) {
        @mkdir(dirname($file), 0755, true);
        @lchown(dirname($file), FILE_UID);
        @lchgrp(dirname($file), FILE_GID);
    }
    writeAtomic($file, jsonEncode($data));
}

/** After a change in the notification centre: logged, his state (the tile) and the centre's part anew */
function caretakerNotifyDone(array $s, string $what): array
{
    logLine('Notifications: ' . ($what === 'silent' ? ($s['silent_until'] ? 'silent until ' . date('Y-m-d H:i', $s['silent_until']) : 'talking again')
        : 'settings saved (' . implode(', ', array_map(fn ($id, $d) => "$id {$d['level']}" . ($d['when'] === 'summary' ? ' summary' : '') . ($d['success'] ? '' : ' no successes'),
            array_keys($s['desks']), $s['desks'])) . ')'));
    return ['ok' => true, 'state' => caretakerScan(), 'part' => officeNotifyPublic()];
}

/** For the page: switched on?, can Unraid be told at all, the last report — and the notification centre's line for his tile */
function caretakerNotifyPublic(array $data): array
{
    return [
        'on'        => officeNotifySettings()['desks']['caretaker']['level'] !== 'alert',
        'center'    => officeNotifyBrief(),
        'available' => is_executable(OFFICE_NOTIFY_BIN),
        'waiting'   => count(array_filter((array) ($data['red'] ?? []), fn ($t) => is_array($t) && ($t['told'] ?? null) === null)),
        'last'      => is_array($data['last'] ?? null) ? $data['last'] : null,
    ];
}

/**
 * His old switch (an older page, the API): since 1.68 his row in the notification centre — on: everything, off: alerts
 * only (he sends none: nothing then); officeNotifyWrite() keeps `on` in notify.json for an older version
 */
function caretakerNotifySet(mixed $on): array
{
    if (!is_bool($on)) {
        throw new Problem('bad_request');
    }
    $s = officeNotifySettings();
    $s['desks']['caretaker']['level'] = $on ? 'all' : 'alert';
    officeNotifyWrite($s, OFFICE_NOTIFY_FILE);
    logLine("Caretaker: reports to Unraid's notifications " . ($on ? 'on' : 'off'));
    return ['ok' => true, 'state' => caretakerScan()];
}

// ===================================================================== noted («I know, thanks»)

/*
 * A recommendation or a note the user already knows about can be put aside:
 * it moves to "Noted" on his page and no longer counts — not in his bubble,
 * his picture, the reception or the Dashboard tile. Kept on the server
 * (data/caretaker/acks.json), because his picture and the tile are worked out
 * from his state file, the same for every browser. Each under the finding's
 * signature: desk, id, level and params (without those that change by
 * themselves, CARETAKER_ACK_DRIFT) and what it says (its English texts check.<id>
 * and check.<id>_how, upgrade audit proposal 9) — so it comes back as soon as its
 * situation changes (another version, another container) or an update changes
 * what it says or recommends; a plain version bump that changes neither keeps
 * it noted. Notes from before 1.44 (their sig without the texts, no `v`) are
 * taken over at the next tour as given for today's texts (caretakerAckStep()):
 * nothing comes back by this change itself. Once it is in place the note
 * is forgotten: back again, it is shown again (like the reports to Unraid).
 * One that doesn't turn up at all any more (its desk let go, a passing state)
 * is kept for CARETAKER_ACK_KEEP. Musts ("required") are never put aside —
 * they are what Unraid's notifications are about, and they stay red.
 */

function caretakerAckFile(): string
{
    return DATA_DIR . '/caretaker/acks.json';
}

/**
 * What a finding is about and says, as one short key: desk:id:hash of its level, its params and its English texts
 * (caretakerAckTexts(); $texts for the tests). $legacy: the key as up to 1.43 (level and params only).
 */
function caretakerAckSig(string $desk, array $f, ?array $texts = null, bool $legacy = false): string
{
    $p = array_diff_key((array) ($f['params'] ?? []), array_flip(CARETAKER_ACK_DRIFT));
    foreach (CARETAKER_ACK_NAMES[$desk . ':' . (string) ($f['id'] ?? '')] ?? [] as $k) {
        if (is_string($p[$k] ?? null)) {
            $p[$k] = (string) preg_replace('/\s*\([^()]*\)/', '', $p[$k]);
        }
    }
    ksort($p);
    $about = [(string) ($f['level'] ?? ''), $p];
    if (!$legacy) {
        $about[] = $texts ?? caretakerAckTexts($desk, (string) ($f['id'] ?? ''));
        // «couldn't check» is a situation of its own: a note given then never hides the same point found not in place
        if (array_key_exists('ok', $f) && $f['ok'] === null) {
            $about[] = 'unchecked';
        }
    }
    return $desk . ':' . (string) ($f['id'] ?? '') . ':' . substr(sha1(jsonEncode($about)), 0, 16);
}

/** What a finding says: check.<id> and check.<id>_how of its desk's English texts (null each when there is none) */
function caretakerAckTexts(string $desk, string $id): array
{
    static $en = [];
    $file = OFFICE_WEB . "/desks/$desk/lang/en.json";
    $stamp = preg_match('/^[a-z][a-z0-9_-]{0,31}\z/', $desk) ? (int) @filemtime($file) : 0;
    if (($en[$desk][0] ?? null) !== $stamp) {
        $en[$desk] = [$stamp, $stamp ? (readJson($file) ?? []) : []];
    }
    return [$en[$desk][1]["check.$id"] ?? null, $en[$desk][1]["check.{$id}_how"] ?? null];
}

/** Noted? By its sig — or a note from before 1.44 under its old sig (not yet taken over by a tour) */
function caretakerAckHas(array $acks, string $desk, array $f): bool
{
    $old = caretakerAckSig($desk, $f, null, true);
    return isset($acks[caretakerAckSig($desk, $f)]) || (isset($acks[$old]) && ($acks[$old]['v'] ?? 1) < 2);
}

/** Can it be put aside? Recommendations and notes that aren't in place */
function caretakerAckable(array $f): bool
{
    return in_array($f['level'] ?? '', ['recommended', 'hint'], true) && ($f['ok'] ?? null) !== true;
}

/**
 * @return array<string, array{desk:string, id:string, time:int, seen:int, v:int}> sig => note, from the file (anything
 *         odd left out); v 2: its sig covers the texts (1.44+), 1: level and params only (taken over at the next tour)
 */
function caretakerAckRead(string $file): array
{
    $out = [];
    foreach ((array) ((readJson($file) ?? [])['acks'] ?? []) as $sig => $a) {
        if (is_string($sig) && preg_match(CARETAKER_ACK_SIG, $sig) && is_array($a)) {
            $out[$sig] = ['desk' => (string) ($a['desk'] ?? ''), 'id' => (string) ($a['id'] ?? ''),
                          'time' => (int) ($a['time'] ?? 0), 'seen' => (int) ($a['seen'] ?? 0), 'v' => ($a['v'] ?? 1) === 2 ? 2 : 1];
        }
    }
    return $out;
}

/**
 * One tour: every finding gets its sig, the noted ones "acked" (never a must:
 * the level is part of the sig, and only those that can be put aside are
 * marked); a note whose point is in place now is forgotten, one still there
 * marked as seen (once a day), one gone for CARETAKER_ACK_KEEP dropped.
 *
 * @param array<string, list<array>> $checks  desk => findings, as caretakerScan() collects them
 * @return array{0: array<string, list<array>>, 1: array<string, array>}  the checks marked, the notes from now on
 */
function caretakerAckStep(array $checks, array $acks, int $now): array
{
    $present = $done = [];
    foreach ($checks as $desk => $list) {
        foreach ((array) $list as $i => $f) {
            if (!is_array($f)) {
                continue;
            }
            $sig = caretakerAckSig((string) $desk, $f);
            $checks[$desk][$i]['sig'] = $sig;
            // a note from before 1.44 (no texts in its sig): taken over as given for what the finding says today
            $old = caretakerAckSig((string) $desk, $f, null, true);
            if (!isset($acks[$sig]) && isset($acks[$old]) && $acks[$old]['v'] < 2) {
                $acks[$sig] = array_merge($acks[$old], ['v' => 2]);
                unset($acks[$old]);
            }
            if (isset($acks[$sig]) && caretakerAckable($f)) {
                $checks[$desk][$i]['acked'] = true;
                $present[$sig] = true;
            } elseif (($f['ok'] ?? null) === true) {
                $done[$sig] = true;
            }
        }
    }
    foreach ($acks as $sig => $a) {
        if (clockPast($a['seen'], $now) === 0) {
            $acks[$sig]['seen'] = $a['seen'] = $now;          // noted while the clock was ahead: its days count from now
        }
        if (isset($present[$sig])) {
            if ($now - $a['seen'] >= CARETAKER_ACK_SEEN) {
                $acks[$sig]['seen'] = $now;
            }
        } elseif (isset($done[$sig]) || $now - $a['seen'] > CARETAKER_ACK_KEEP) {
            unset($acks[$sig]);
        }
    }
    return [$checks, $acks];
}

/** After every tour: marks the noted findings, keeps the file tidy. $file and $now are there for the tests. */
function caretakerAckApply(array $checks, ?string $file = null, ?int $now = null): array
{
    $file ??= caretakerAckFile();
    $old = caretakerAckRead($file);
    [$checks, $acks] = caretakerAckStep($checks, $old, $now ?? time());
    if ($acks !== $old) {
        try {
            caretakerWrite($file, ['acks' => $acks]);
        } catch (Throwable $e) {             // the marks still count; tidied on the next tour
            logLine('Caretaker: could not write what was noted: ' . $e->getMessage());
        }
    }
    return $checks;
}

/** «I know, thanks» ($on) or «Bring back» for one finding, by the sig the page got with it */
function caretakerAck(mixed $sig, bool $on): array
{
    if (!is_string($sig) || !preg_match(CARETAKER_ACK_SIG, $sig)) {
        throw new Problem('bad_request');
    }
    $file = caretakerAckFile();
    if ($on) {
        $found = null;
        foreach (caretakerScan()['checks'] as $desk => $list) {     // as things are right now, only desks that work here
            foreach ($list as $f) {
                if (($f['sig'] ?? null) === $sig) {
                    $found = ['desk' => (string) $desk] + $f;
                }
            }
        }
        if ($found === null || ($found['ok'] ?? null) === true) {
            throw new Problem('ack_gone');
        }
        if (!caretakerAckable($found)) {
            throw new Problem('ack_required');
        }
        $acks = caretakerAckRead($file);
        $acks[$sig] = ['desk' => $found['desk'], 'id' => (string) $found['id'], 'time' => time(), 'seen' => time(), 'v' => 2];
        $what = "{$found['desk']}.{$found['id']}";
    } else {
        $acks = caretakerAckRead($file);
        if (!isset($acks[$sig])) {
            return ['ok' => true, 'state' => caretakerScan()];     // already back (another browser)
        }
        $what = "{$acks[$sig]['desk']}.{$acks[$sig]['id']}";
        unset($acks[$sig]);
    }
    caretakerWrite($file, ['acks' => $acks]);
    logLine("Caretaker: $what " . ($on ? 'noted («I know, thanks»)' : 'brought back'));
    return ['ok' => true, 'state' => caretakerScan()];
}

/** What the office as a whole needs or benefits from */
function caretakerChecks(): array
{
    $out = [];
    $version = preg_match('/version="([^"]+)"/', (string) @file_get_contents('/etc/unraid-version'), $m) ? $m[1] : null;
    $out[] = finding('unraid', 'required', $version === null ? null : version_compare($version, CARETAKER_UNRAID_MIN, '>='),
        ['version' => $version ?? '?', 'min' => CARETAKER_UNRAID_MIN]);
    // Unraid 8 switches off an office whose .plg doesn't name it: say so before the OS update, not after
    if ($tested = caretakerUnraidTested($version)) {
        $out[] = $tested;
    }

    // the office itself: a newer release?
    $office = officeUpdateInfo();
    // GitHub not reached (offline, not public, an error): «couldn't check», never «up to date» (truth review O9)
    $out[] = finding('office_update', 'recommended', $office['newer'] ? false : (($office['latest'] ?? null) === null ? null : true),
        ['version' => AGENT_VERSION, 'latest' => (string) ($office['latest'] ?? '')], '#/caretaker/office');

    // the data folder and the one above it: root's alone (review 2026-10-15) - the command shown, never run
    $trust = officeDataTrust(DATA_DIR, officeHomeIsOwn(DATA_DIR_USER));
    $out[] = finding('data_trust', 'recommended', $trust['ok'], ['paths' => implode(', ', $trust['paths']), 'cmd' => $trust['cmd']]);
    // the office's RAM folder small, and room left on /run where it lies (lib/rundir.php: /run is shared with Docker)
    array_push($out, ...runDirChecks());
    // Unraid's standard shares (lib/firsthome.php): system holds Docker's image and libvirt's — without it neither Docker
    // nor Kopia runs. A new one he offers to create (his card's button); one that was there and is gone: said, never made
    $std = homeMissing();
    $fresh = homeFreshNames($std['missing']);
    $gone = array_values(array_diff(array_column($std['missing'], 'share'), $fresh));
    $out[] = $gone
        ? finding('std_shares_gone', 'recommended', false, ['shares' => implode(', ', $gone), 'n' => count($gone)], 'shares')
        : finding('std_shares', 'recommended', !$fresh, ['shares' => implode(', ', $fresh), 'n' => count($fresh)]);
    $out[] = finding('community_apps', 'recommended', housePlugin('community.applications'), [], 'plugins');
    if (!in_array('advisor', staffHired(), true)) {      // once hired, the consultant looks after them
        $out[] = finding('fix_common_problems', 'recommended', housePlugin('fix.common.problems'), [], 'apps');
        $out[] = finding('files_viewer', 'recommended', housePlugin('filesviewer'), [], 'apps');
    }

    // do Unraid's notifications (backup errors, disks …) reach anybody?
    $cfg = readCfg('/boot/config/plugins/dynamix/dynamix.cfg', true);
    $alert = (int) ($cfg['notify']['alert'] ?? 0);
    $mail = ($alert & 2) && !empty($cfg['ssmtp']['server']) && !empty($cfg['ssmtp']['RcptTo']);
    $agents = ($alert & 4) && (glob('/boot/config/plugins/dynamix/notifications/agents/*.sh') ?: []);
    $out[] = finding('notifications', 'recommended', $mail || $agents, [], 'notifications');
    $subject = trim((string) ($cfg['ssmtp']['Subject'] ?? ''));
    if ($mail && $subject !== '' && stripos($subject, hostname()) === false) {
        $out[] = finding('mail_subject', 'hint', false, ['subject' => $subject, 'host' => hostname()], 'notifications');
    }
    // Unraid's own API service: its notification bell (the office's reports show there too) and parts of its web UI need it
    if ($api = caretakerApiFinding(caretakerApiUp())) {
        $out[] = $api;
    }

    // Unraid 7.3.2: a container without a picture makes its Docker page and Dashboard flood /var/log
    if (function_exists('cleanupIconLoopRisk')) {
        $loop = cleanupIconLoopRisk();
        if ($loop['affected']) {
            $out[] = finding('icon_loop', 'recommended', !$loop['risk'], ['version' => $loop['version'], 'n' => $loop['containers']],
                in_array('cleanup', staffHired(), true) ? '#/cleanup/tidy' : 'docker');      // her rooms: «Tidying up»
        }
    }
    // a container pointing at a network Docker no longer has (deleted, or re-created with a new ID): it won't start
    array_push($out, ...caretakerNetworkFindings());

    // other backup tools: worth knowing, so nothing runs twice by accident
    foreach (housePlugins() as $p) {
        if (preg_match('/backup/i', $p['name'])) {
            $out[] = finding('other_backup_plugin', 'hint', null, ['name' => $p['name']], 'plugins');
        }
    }
    foreach (houseContainers() as $c) {
        if (preg_match('/backup|duplicati|restic|borg|urbackup|duplicacy/i', $c['name'] . ' ' . $c['image'])) {
            $out[] = finding('other_backup_container', 'hint', null, ['name' => $c['name'], 'image' => $c['image']], 'docker');
        }
    }
    foreach (glob('/boot/config/plugins/user.scripts/scripts/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        if (preg_match('/backup|sicherung/i', $name)) {
            $out[] = finding('other_backup_script', 'hint', null, ['name' => $name], 'userscripts');
        }
    }
    // the last stop wasn't clean (the night watchman's verdict, agent/lib/paritywhy.php): what to change so the array stops in
    // time — while it applies; gone once a later stop was clean
    if (function_exists('watchmanParityFinding') && in_array('watchman', staffHired(), true) && ($parity = watchmanParityFinding())) {
        $out[] = $parity;
    }
    array_push($out, ...caretakerMonitoringChecks());
    array_push($out, ...caretakerPartnerFindings());
    // the USO network (agent/lib/usonet.php): only while this server is in it — the node tagged, its peers only USO nodes,
    // its helper the pinned one and running, contact with its coordination server (RAM and the flash only)
    array_push($out, ...usonetChecks());
    // Unraid's syslog server for the router (agent/lib/watchnet.php): the share, rotation, exports, UDP 514, a loop; the server
    // off while the night watchman is hired and the Consultant's router guide was opened — the flash and emhttp's ini files only
    if (function_exists('watchnetChecks')) {
        $hired = staffHired();
        array_push($out, ...watchnetChecks(['hired' => in_array('watchman', $hired, true), 'guide' => watchnetGuideSeen(),
            'link' => in_array('advisor', $hired, true) ? '#/advisor' : 'settings']));
    }
    return $out;
}

/**
 * The Unraid the office was tested on (OFFICE_UNRAID_TESTED, src/place.php) — recommended, never required: the office
 * runs on a newer 7.x, but the .plg's max (officeUnraidMax(), <major>.99.99) makes Unraid switch it off at the first
 * boot of the next major (the .plg moved to plugins-error, the office and its nightly backups gone, no notification).
 * Not in place («look for an office release first») when this Unraid is newer than the tested major.minor, or within
 * the last minor before max. Null: the version unknown.
 */
function caretakerUnraidTested(?string $version, string $tested = OFFICE_UNRAID_TESTED): ?array
{
    if ($version === null || !preg_match('/^(\d+)\.(\d+)/', $version, $m) || !preg_match('/^(\d+)\.(\d+)\z/', $tested, $t)) {
        return null;
    }
    $max = officeUnraidMax($tested);
    $beyond = version_compare("$m[1].$m[2]", $tested, '>');
    $nearMax = version_compare($version, implode('.', array_slice(explode('.', $max), 0, 2)), '>=');
    return finding('unraid_tested', 'recommended', !($beyond || $nearMax),
        ['version' => $version, 'tested' => $tested, 'next' => (string) ((int) $t[1] + 1)], 'plugins');
}

/**
 * Containers whose network is gone — recommended: the office works on, the container doesn't. Docker keeps a
 * container's networks by name and by ID (HostConfig.NetworkMode, NetworkSettings.Networks.<name>.NetworkID); a
 * custom network deleted (or a Compose stack's network gone with its stack) leaves the name pointing nowhere, one
 * deleted and created again under the same name has a new ID while the container still holds the old one — Docker
 * prefers the ID for user-defined networks. Either way `docker start` fails («network … not found») and Unraid's
 * autostart logs an error instead. One finding per container and network, a link to Unraid's Docker page.
 * Read-only: `docker ps`, `docker inspect`, `docker network ls` — nothing is changed, no disk is woken. Nothing to
 * say while Docker is down or its networks can't be listed.
 *
 * @param list<array>|null          $inspect   `docker inspect` of the containers (tests); null: ask Docker
 * @param array<string,string>|null $networks  Docker's networks, full ID => name (tests); null: ask Docker
 */
function caretakerNetworkFindings(?array $inspect = null, ?array $networks = null): array
{
    if ($inspect === null || $networks === null) {
        $facts = caretakerNetworkFacts();
        if ($facts === null) {
            return [];
        }
        [$inspect, $networks] = $facts;
    }
    $out = [];
    foreach (caretakerNetworkGaps($inspect, $networks) as $g) {
        $params = ['name' => $g['name'], 'network' => $g['network']];
        $out[] = $g['recreated'] ? finding('network_recreated', 'recommended', false, $params, 'docker')
                                 : finding('network_gone', 'recommended', false, $params, 'docker');
    }
    return $out;
}

/** The networks Docker has, from `docker network ls --no-trunc --format '{{.ID}}\t{{.Name}}'`: full ID => name */
function caretakerNetworkList(string $ls): array
{
    $list = [];
    foreach (rows($ls) as $f) {
        if (count($f) === 2 && preg_match('/^[0-9a-f]{12,64}$/', $f[0]) && $f[1] !== '') {
            $list[$f[0]] = $f[1];
        }
    }
    return $list;
}

/**
 * What caretakerNetworkGaps() needs, from Docker: [inspect of all containers, network list] — or null (Docker down,
 * no answer). The networks are listed after the inspect: one created in between can't make a container look lost.
 * Through houseDocker(): his checks run in the agent's round (B15).
 */
function caretakerNetworkFacts(): ?array
{
    if (!bin('docker') || !file_exists('/var/run/docker.sock')) {
        return null;
    }
    [$exit, $ids] = houseDocker(['ps', '-aq', '--no-trunc']);
    $ids = array_values(array_filter(array_map('trim', explode("\n", $ids))));
    if ($exit !== 0) {
        return null;
    }
    if (!$ids) {
        return [[], []];
    }
    // exit 1 when a container went away meanwhile — the others are still in the answer
    [, $out] = houseDocker(array_merge(['inspect'], $ids));
    $inspect = json_decode($out, true);
    if (!is_array($inspect)) {
        return null;
    }
    [$exit, $ls] = houseDocker(['network', 'ls', '--no-trunc', '--format', '{{.ID}}\t{{.Name}}']);
    $networks = caretakerNetworkList($ls);
    return $exit === 0 && $networks ? [$inspect, $networks] : null;
}

const CARETAKER_NET_BUILTIN = ['', 'default', 'bridge', 'host', 'none'];    // Docker's own: always there, found by name

/**
 * Which container points at which missing network. A network by its name in HostConfig.NetworkMode and as a key of
 * NetworkSettings.Networks, by its ID in Networks.<name>.NetworkID (or a NetworkMode given as an ID). Docker's own
 * networks (bridge, host, none, default) and `container:<other>` are fine. Sorted by container name.
 *
 * @param list<array>          $inspect
 * @param array<string,string> $networks  full ID => name; empty: nothing to say (Docker always has its own three)
 * @return list<array{name:string, network:string, recreated:bool}>  recreated: the name exists, the ID it holds doesn't
 */
function caretakerNetworkGaps(array $inspect, array $networks): array
{
    if (!$networks) {
        return [];
    }
    $names = array_flip(array_map('strval', $networks));
    $ids = array_flip(array_map('strval', array_keys($networks)));
    $byId = function (string $ref, array $among): bool {
        if (!preg_match('/^[0-9a-f]{12,64}$/', $ref)) {
            return false;
        }
        foreach ($among as $id) {
            if (str_starts_with((string) $id, $ref)) {
                return true;
            }
        }
        return false;
    };
    $out = [];
    foreach ($inspect as $c) {
        $name = is_array($c) ? ltrim((string) ($c['Name'] ?? ''), '/') : '';
        if ($name === '') {
            continue;
        }
        $held = [];         // names and IDs this container's Networks already account for
        foreach ((array) ($c['NetworkSettings']['Networks'] ?? []) as $net => $ep) {
            $net = (string) $net;
            if (in_array($net, CARETAKER_NET_BUILTIN, true)) {
                continue;
            }
            $id = is_array($ep) ? (string) ($ep['NetworkID'] ?? '') : '';
            $held[] = $net;
            if ($id !== '') {
                $held[] = $id;
            }
            if (!isset($names[$net])) {
                if ($id === '' || !isset($ids[$id])) {          // still there by its ID: Docker finds it so
                    $out[] = ['name' => $name, 'network' => $net, 'recreated' => false];
                }
            } elseif ($id !== '' && !isset($ids[$id])) {
                $out[] = ['name' => $name, 'network' => $net, 'recreated' => true];
            }
        }
        $mode = (string) ($c['HostConfig']['NetworkMode'] ?? '');
        if (in_array($mode, CARETAKER_NET_BUILTIN, true) || str_starts_with($mode, 'container:')
            || in_array($mode, $held, true) || $byId($mode, $held)) {
            continue;
        }
        if (!isset($names[$mode]) && !$byId($mode, array_keys($ids))) {
            $out[] = ['name' => $name, 'network' => preg_match('/^[0-9a-f]{64}$/', $mode) ? substr($mode, 0, 12) : $mode,
                      'recreated' => false];
        }
    }
    usort($out, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['network'], $b['network']));
    return $out;
}

/**
 * Recommended, not required: the office works without the API — but Unraid's own bell, where the office's reports show
 * too, doesn't (mail and push agents still go: Unraid's notify script sends those itself). Null: nothing to say.
 */
function caretakerApiFinding(?bool $up): ?array
{
    return $up === null ? null : finding('api_down', 'recommended', $up, [], 'management');
}

/**
 * Is Unraid's API service running? One question it answers without a key — `isSSOEnabled`, which Unraid's login page
 * asks too — straight over its Unix socket (PHP's curl in-process: no key, no header but the content type, no nginx,
 * no network; ~2 ms, at most CARETAKER_API_WAIT_MS). Never in the night shift (the team lead's checks run in the agent
 * only). Null: no API on this Unraid (before 7.2 without the Connect plugin) or no curl — nothing to say.
 */
function caretakerApiUp(string $sock = CARETAKER_API_SOCK, string $rc = CARETAKER_API_RC, int $waitMs = CARETAKER_API_WAIT_MS): ?bool
{
    if (!is_file($rc) || !function_exists('curl_init')) {
        return null;
    }
    clearstatcache(true, $sock);
    $st = @lstat($sock);
    if (!$st || ($st['mode'] & 0170000) !== 0140000) {
        return false;                       // no socket: the service isn't there
    }
    $body = '';
    $c = curl_init('http://localhost/graphql');
    curl_setopt_array($c, [
        CURLOPT_UNIX_SOCKET_PATH => $sock,
        CURLOPT_POST              => true,
        CURLOPT_POSTFIELDS        => CARETAKER_API_QUERY,
        CURLOPT_HTTPHEADER        => ['Content-Type: application/json'],
        CURLOPT_FOLLOWLOCATION    => false,
        CURLOPT_PROXY             => '',
        CURLOPT_NOPROXY           => '*',
        CURLOPT_CONNECTTIMEOUT_MS => min(1000, $waitMs),
        CURLOPT_TIMEOUT_MS        => $waitMs,
        CURLOPT_WRITEFUNCTION     => function ($c, string $chunk) use (&$body): int {
            if (strlen($body) > 65536) {
                return 0;                   // far more than the answer is: stop reading (no JSON then)
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    curl_exec($c);
    $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    unset($c);
    $j = $status === 200 ? json_decode($body, true) : null;
    return is_array($j) && is_bool($j['data']['isSSOEnabled'] ?? null);
}

// ===================================================================== partner offices

/**
 * After a pairing action (add, accept, finish, end, «Ask now»): his state anew at once — caretaker.json holds the new
 * cards when the page reloads (until 1.59 a reload said «No partner yet» until the next tour). The action's answer goes
 * back as it is; a tour that fails is only logged.
 */
function caretakerPartnerDone(array $answer): array
{
    $GLOBALS['ctLastScan'] = time();
    try {
        caretakerScan();
    } catch (Throwable $e) {
        logLine('Partner offices: the cards anew after the pairing failed: ' . $e->getMessage());
    }
    return $answer;
}

/** His state's `partners`: the cards (agent/lib/partner.php partnerPublic(): files only, never a key or a block) */
function caretakerPartners(): array
{
    try {
        return partnerPublic();
    } catch (Throwable $e) {
        logLine('Partner offices: the cards failed: ' . $e->getMessage());
        return ['pairs' => [], 'pending' => [], 'silent_after' => PARTNER_SILENT_AFTER];
    }
}

/**
 * His kept state (data/caretaker.json, what every look of the page shows first) follows the USO network between his
 * tours: a join or leave under way, its step, the node in, a peer online, direct or at a new address — when the card's
 * picture changed, the state's `usonet` and the partner cards are written anew (the tour's other parts stay as they
 * are, with the tour's time). Before (1.71.0) the picture written mid-join — «joining, fetching the helper» — was
 * served as fresh for up to five minutes after the node was in, and the page fell back to it after every look
 * (2026-10-23, the lab). The partner cards follow pairs.json and Mr. Backupsy's settings.ini too (a changed address,
 * the levels he applied: the cards say it at once, 2026-10-23). Every 5 s at most; RAM and the flash only (usonetPublic()),
 * two stats.
 */
function caretakerUsonetFollow(int $now): void
{
    if ($now < ($GLOBALS['ctNetNext'] ?? 0)) {
        return;
    }
    $GLOBALS['ctNetNext'] = $now + 5;
    $p = caretakerUsonet();
    // a peer's direct/relay left out (review 1.72.0 L4): the office's own probes flip it - each flip rewrote the kept state
    // in the data folder (an HDD pool kept awake); it comes along with the next real change or tour
    $sig = md5(jsonEncode([$p['state'] ?? '', $p['job'] ?? null, $p['slow'] ?? false, $p['ips'] ?? [], $p['tagged'] ?? null, $p['foreign'] ?? 0, $p['why'] ?? '',
        array_map(fn (array $x) => [$x['name'], $x['ips'], $x['online'], $x['tagged']], $p['peers'] ?? [])]));
    $files = caretakerPartnersStamp();
    $netNew = $sig !== ($GLOBALS['ctNetSig'] ?? null);
    $filesNew = $files !== ($GLOBALS['ctPartSig'] ?? null);
    if (!$netNew && !$filesNew) {
        return;
    }
    $GLOBALS['ctNetSig'] = $sig;
    $GLOBALS['ctPartSig'] = $files;
    $file = deskFile('caretaker');
    $state = readJson($file);
    if (!is_array($state) || !array_key_exists('usonet', $state)) {
        return;         // no tour yet (the first one writes it)
    }
    $changed = false;
    if (jsonEncode((array) $state['usonet']) !== jsonEncode($p)) {
        $state['usonet'] = $p;
        $changed = true;
    }
    // the partner cards too (files only): which pair's partner is online in the network at another address follows the
    // network — a partner that joined anew has a new address (2026-10-23, the lab: the card said nothing until a tour)
    if (array_key_exists('partners', $state) && ($changed || $filesNew)) {
        $state['partners'] = caretakerPartners();
        $changed = true;
    }
    if (!$changed) {
        return;         // the same picture already
    }
    try {
        writeAtomic($file, jsonEncode($state));
    } catch (Throwable $e) {
        logLine('USO network: the card in the kept state could not be written: ' . $e->getMessage());
    }
}

/** When pairs.json and Mr. Backupsy's settings.ini were written last (the partner cards follow them between tours) */
function caretakerPartnersStamp(): string
{
    $out = '';
    foreach ([partnerDir() . '/pairs.json', defined('BACKUP_DATA_DIR') ? BACKUP_DATA_DIR . '/settings.ini' : null] as $f) {
        if ($f !== null) {
            clearstatcache(true, $f);
            $out .= @filemtime($f) . ':' . @filesize($f) . ';';
        }
    }
    return $out;
}

/** His state's `usonet`: the USO network's card (agent/lib/usonet.php usonetPublic(): never a key) */
function caretakerUsonet(): array
{
    try {
        $p = usonetPublic();
        usonetProbe($p);        // a relayed peer gets a few pings so its path goes direct (the card's «relayed» is only the start)
        return $p;
    } catch (Throwable $e) {
        logLine('USO network: the card failed: ' . $e->getMessage());
        return ['joined' => false, 'state' => 'off'];
    }
}

/** Has a backup run with a partner's part ended after the partners were asked last? Two stats; the run is read once */
function caretakerPartnersSent(): bool
{
    $f = defined('BACKUP_DATA_DIR') ? BACKUP_DATA_DIR . '/state/last-run.json' : '';
    clearstatcache();
    $at = $f !== '' ? (int) @filemtime($f) : 0;
    if ($at === 0 || $at <= (int) @filemtime(partnerDir() . '/state.json')) {
        return false;
    }
    if (($GLOBALS['ctPartnerRun']['at'] ?? null) !== $at) {
        $GLOBALS['ctPartnerRun'] = ['at' => $at, 'sent' => is_array(readJson($f)['partner'] ?? null)];
    }
    return $GLOBALS['ctPartnerRun']['sent'];
}

/**
 * Every 15 minutes the mutual watch (php agent.php job partner-ping, handed to atd — never here in the tick): only
 * while there are pairs, only when state.json is older than that (one stat each), and not again within 15 minutes
 * of the last start (a job that fails to write would be started every minute otherwise).
 */
function caretakerPartnerTick(int $now): void
{
    // restore tickets that ended: their lines out of authorized_keys (and a new server's ticket pairs gone) — at the
    // agent's start and once a day; nothing there: a stat or two
    if ($now - clockPast((int) ($GLOBALS['ctTicketTidy'] ?? 0), $now) >= PARTNER_TICKET_TIDY) {
        $GLOBALS['ctTicketTidy'] = $now;
        try {
            if (partnerTicketsTidy($now) > 0) {
                $GLOBALS['ctLastScan'] = 0;         // the cards anew at the next minute
            }
        } catch (Throwable $e) {
            logLine('Partner offices: the tickets\' tidy failed: ' . $e->getMessage());
        }
    }
    // 2.0.2 (M11): a backup that sent to a partner ended since the last look: asked now - what it holds, and how full it is,
    // has changed (the card and Mr. Backupsy's row showed the numbers from before it for up to a quarter of an hour)
    $wait = caretakerPartnersSent() ? 60 : PARTNER_PING_EVERY;
    if ($now - clockPast((int) ($GLOBALS['ctPartnerLaunch'] ?? 0), $now) < $wait) {
        return;
    }
    clearstatcache();
    if (!is_file(partnerDir() . '/pairs.json') || ($wait === PARTNER_PING_EVERY && $now - clockPast((int) @filemtime(partnerDir() . '/state.json'), $now) < PARTNER_PING_EVERY)) {
        return;
    }
    $GLOBALS['ctPartnerLaunch'] = $now;
    if (isset($GLOBALS['ctPartnerRun'])) {
        $GLOBALS['ctPartnerRun']['sent'] = false;       // once per run, also when the look can't write what it heard
    }
    try {
        hostLaunch('partner-ping', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'partner-ping']);
    } catch (Throwable $e) {
        logLine('Partner offices: the mutual watch could not be started: ' . $e->getMessage());
    }
}

/**
 * The office's reports (2026-11-22, the owner: the office learns the makers' news by itself and I tell it): every
 * REPORT_WATCH_TICK a look whether the background look is due (no inbox: nothing; else a read of reports.json,
 * reportWatchDue()) — the GET itself in its job through atd (php agent.php job report-watch), never here in the tick
 */
function caretakerReportTick(int $now): void
{
    if ($now - clockPast((int) ($GLOBALS['ctReportLook'] ?? 0), $now) < REPORT_WATCH_TICK) {
        return;
    }
    $GLOBALS['ctReportLook'] = $now;
    if (officeFeedbackUrl() === '' || !reportWatchDue(reportsRead(), $now)) {
        return;
    }
    try {
        hostLaunch('report-watch', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'report-watch']);
    } catch (Throwable $e) {
        logLine('Caretaker: the reports\' look could not be started: ' . $e->getMessage());
    }
}

/**
 * The mutual watch's job (one at a time: its lock in RAM): every partner asked, the answers kept; a silent one told to
 * Unraid's notifications (warning) once per silence and again every 24 h — unless «I know, thanks» was said to his
 * finding partner_silent (the same sig as on his page).
 */
function caretakerPartnerWatch(): int
{
    if (!partnerDirReady(partnerRunDir())) {
        return 1;
    }
    $lock = @fopen(partnerRunDir() . '/ping.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 0;
    }
    $acks = caretakerAckRead(caretakerAckFile());
    $finding = fn (array $p, array $e) => finding('partner_silent', 'recommended', false, partnerSilentParams($p, $e), '#/caretaker/partner');
    $before = partnerStateRead();
    $after = partnerWatch(
        fn (array $p, array $e) => caretakerAckHas($acks, 'caretaker', $finding($p, $e)),
        function (array $p, array $e) {
            $lang = officeNotifyLang();
            $params = partnerSilentParams($p, $e);
            $tailnet = ($e['tailnet'] ?? null) === null ? '' : "\n" . officeNotifyText('caretaker', $e['tailnet'] ? 'notify.partner_tailnet_online' : 'notify.partner_tailnet_offline', $params, $lang);
            $sent = officeNotify(
                officeNotifyText('caretaker', 'notify.partner_silent_subject', $params, $lang),
                officeNotifyText('caretaker', 'notify.partner_silent_description', $params, $lang),
                'warning',
                officeNotifyText('caretaker', 'notify.partner_silent_message', $params, $lang) . $tailnet,
                officeNotifyLink('#/caretaker/partner'),
                'caretaker',
                'partner_silent',
            );
            logLine("Partner offices: {$p['name']} ({$p['id']}) is silent since {$params['since']} — " . ($sent ? 'told' : 'could not tell') . " Unraid's notifications");
            return $sent;
        },
    );
    // something a card shows changed (reachable, what they keep, an older partner's agreed list): the Team Lead's tick
    // draws his cards anew at its next round (this job is a process of its own, without the desks)
    $card = fn (array $st) => array_map(fn ($e) => array_intersect_key((array) $e, array_flip(['reachable', 'why', 'answer', 'status', 'offer'])), (array) ($st['pairs'] ?? []));
    if ($card($before) !== $card($after)) {
        partnerRescanAsk();
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return 0;
}

/**
 * partner_silent per pair (recommended; in place while it answers): from the files only. 2026-10-16, a server set up
 * anew with its flash kept: partner_no_pair while a partner answers but doesn't know this pair any more (recommended:
 * the office works, only the copies there stop — the copies of theirs kept here stay, they are the user's), and
 * partner_line_orphan for each line in authorized_keys of a pair this office doesn't know (recommended: the door lets
 * that key knock and refuses it; removed only on the click, partner_line_remove). Both only while so.
 */
function caretakerPartnerFindings(): array
{
    $out = [];
    $state = partnerStateRead();
    $now = time();
    $pairs = partnerPairs();
    foreach ($pairs as $p) {
        $e = is_array($state['pairs'][$p['id']] ?? null) ? $state['pairs'][$p['id']] : [];
        // left over from an earlier pairing (2026-10-29): not «silent» — not heard since a newer pair of the same partner was made
        $newer = partnerSupersededBy($p, $pairs, $state, $now);
        if ($newer !== null) {
            $out[] = finding('partner_superseded', 'recommended', false, ['name' => $p['name'], 'pair' => $p['id'], 'newer' => $newer['id'],
                'paired' => date('Y-m-d H:i', $newer['paired'])], '#/caretaker/partner');
            continue;
        }
        $silent = partnerSilent($p, $e, $now);
        $out[] = finding('partner_silent', 'recommended', !$silent, $silent ? partnerSilentParams($p, $e) : ['name' => $p['name'], 'pair' => $p['id']], '#/caretaker/partner');
        if ($p['my_key'] !== null && ($e['reachable'] ?? null) === true && ($e['why'] ?? null) === 'no_pair') {
            $out[] = finding('partner_no_pair', 'recommended', false, ['name' => $p['name'], 'pair' => $p['id']], '#/caretaker/partner');
        }
    }
    foreach (partnerOrphanLines() as $o) {
        // _quiet: it hasn't knocked since this server started (the door's marks are in RAM)
        $params = ['pair' => $o['id'], 'from' => $o['from'] !== '' ? $o['from'] : '?'];
        $out[] = $o['knocked'] !== null
            ? finding('partner_line_orphan', 'recommended', false, $params + ['knocked' => date('Y-m-d H:i', $o['knocked'])], '#/caretaker/partner')
            : finding('partner_line_orphan_quiet', 'recommended', false, $params, '#/caretaker/partner');
    }
    return $out;
}

/**
 * «Remove this line» of partner_line_orphan: the line of exactly that id out of authorized_keys on the flash — only
 * while it is still one of no pair this office knows (looked up again now), never anything else
 */
function caretakerPartnerLineRemove(array $r): array
{
    $id = partnerOrphanRemove(textField($r, 'pair'));
    return ['ok' => true, 'pair' => $id, 'state' => caretakerScan()];
}

// ===================================================================== monitoring

/*
 * Once monitoring is in use here — a Node Exporter or a Prometheus, found the
 * consultant's way (ADVISOR_EXTERNALS) —, he follows the office's numbers
 * along the chain: fresh in their folder (lib/metrics.php) → the Node
 * Exporter reads that folder → Prometheus answers → it has an "up" target for
 * the Node Exporter. Without either of them nothing is missing. He never
 * writes prometheus.yml: the consultant has one ready to copy.
 */
function caretakerMonitoringChecks(): array
{
    if (!function_exists('advisorFindContainer')) {
        return [];
    }
    $containers = houseContainers();
    $node = null;
    if (housePlugin(ADVISOR_EXTERNALS['nodeexporter']['plugin'])) {
        $node = ['kind' => 'plugin', 'there' => true, 'name' => 'Prometheus Node Exporter'];
    } elseif ($c = advisorFindContainer(ADVISOR_EXTERNALS['nodeexporter'], $containers)) {
        $node = ['kind' => 'container', 'there' => true, 'name' => $c['name']];
    }
    $prom = advisorFindContainer(ADVISOR_EXTERNALS['prometheus'], $containers);
    if ($node === null && $prom === null) {
        return [];
    }
    $advisor = in_array('advisor', staffHired(), true) ? '#/advisor' : 'docker';
    $dir = metricsDir();
    $out = [finding('metrics_written', 'recommended', metricsFresh($dir), ['dir' => $dir])];
    // what the last write left out: for the room where the folder lies (something else fills it), for the size cap (to know)
    $left = metricsLeftOut();
    if ($left !== null && $left['free'] !== null) {
        $out[] = finding('metrics_room', 'recommended', $left['room'] === 0 && $left['written'],
            ['dir' => $dir, 'free' => intdiv(max(0, $left['free']), 1024), 'floor' => intdiv(METRICS_ROOM_FLOOR, 1024), 'max' => intdiv(METRICS_MAX_BYTES, 1024)]);
    }
    if ($left !== null && $left['size'] > 0) {
        $out[] = finding('metrics_size', 'hint', false, ['n' => $left['size'], 'max' => intdiv(METRICS_MAX_BYTES, 1024)]);
    }
    if ($node !== null) {
        $out[] = finding('metrics_textfile', 'recommended',
            advisorNodeTextfile($node, $node['kind'] === 'container' ? houseInspect($node['name']) : null), ['name' => $node['name'], 'dir' => METRICS_HOST_DIR], $advisor);
    }
    if ($prom === null) {
        $out[] = finding('metrics_no_prometheus', 'hint', null, [], $advisor);
        return $out;
    }
    $p = caretakerPrometheus($prom);
    $out[] = finding('metrics_prometheus', 'recommended', $p['ready'], ['name' => $prom['name']], 'docker');
    if ($p['ready'] && $p['node'] === 'none') {
        $ip = preg_match('#^https?://([^/:]+)#', (string) houseGuiUrl(), $m) ? $m[1] : '<server-ip>';
        $out[] = finding('metrics_node_job', 'recommended', false, ['target' => "$ip:9100"], $advisor);
    } elseif ($p['ready'] && $p['node'] !== null) {
        $out[] = finding('metrics_node_target', 'recommended', $p['node']['up'], ['target' => $p['node']['target']]);
    }
    return $out;
}

/**
 * Asks the Prometheus container (in the host's network, seconds at most;
 * at most every CARETAKER_PROM_ASK) whether it is ready and how its target
 * for the Node Exporter is.
 *
 * @param array{name:string, running:bool} $c
 * @return array{ready:?bool, node:'none'|array{up:bool, target:string}|null}  ready null: couldn't tell; node null: not asked or an odd answer
 */
function caretakerPrometheus(array $c): array
{
    if (!$c['running']) {
        return ['ready' => false, 'node' => null];
    }
    $cached = $GLOBALS['ctProm'][$c['name']] ?? null;
    if ($cached !== null && time() - $cached['at'] < CARETAKER_PROM_ASK) {
        return $cached['result'];
    }
    $where = caretakerPrometheusUrl(houseInspect($c['name']));
    $result = ['ready' => null, 'node' => null];
    if ($where !== null) {
        [$url, $own] = $where;
        [$exit, $code] = hostNet(['curl', '-s', '-m', '3', '-o', '/dev/null', '-w', '%{http_code}', "$url/-/ready"], 10);
        $ready = $exit === 0 && trim($code) === '200';
        // on an address of its own (br0) the host may not be allowed to reach it: that is "couldn't tell"
        $result['ready'] = $ready ? true : ($own && $exit !== 0 ? null : false);
        if ($ready) {
            [$exit, $body] = hostNet(['curl', '-s', '-m', '5', "$url/api/v1/targets?state=active"], 10);
            $result['node'] = $exit === 0 ? caretakerNodeTarget(json_decode($body, true)) : null;
        }
    }
    $GLOBALS['ctProm'][$c['name']] = ['at' => time(), 'result' => $result];
    return $result;
}

/**
 * Where the host reaches Prometheus, from docker inspect: its port (9090, or
 * --web.listen-address), published on the host or in the host's network →
 * 127.0.0.1; otherwise the container's own address (own = true).
 *
 * @return array{0:string, 1:bool}|null  the address, whether it is the container's own
 */
function caretakerPrometheusUrl(?array $i): ?array
{
    if ($i === null) {
        return null;
    }
    $port = 9090;
    foreach ((array) ($i['Args'] ?? []) as $a) {
        if (is_string($a) && preg_match('/^--web\.listen-address=\S*:(\d{1,5})$/D', $a, $m)) {
            $port = (int) $m[1];
        }
    }
    if (($i['HostConfig']['NetworkMode'] ?? '') === 'host') {
        return ["http://127.0.0.1:$port", false];
    }
    foreach ((array) ($i['NetworkSettings']['Ports']["$port/tcp"] ?? []) as $b) {
        $host = (string) ($b['HostIp'] ?? '');
        $hostPort = (string) ($b['HostPort'] ?? '');
        if (preg_match('/^\d{1,5}$/D', $hostPort) && (in_array($host, ['', '0.0.0.0', '::'], true) || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))) {
            return ['http://' . (in_array($host, ['', '0.0.0.0', '::'], true) ? '127.0.0.1' : $host) . ":$hostPort", false];
        }
    }
    foreach ((array) ($i['NetworkSettings']['Networks'] ?? []) as $net) {
        $ip = (string) ($net['IPAddress'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ["http://$ip:$port", true];
        }
    }
    return null;
}

/**
 * The Node Exporter's target in Prometheus' /api/v1/targets: a job named
 * like "node" or an address on port 9100 — up when one of them is.
 *
 * @return 'none'|array{up:bool, target:string}|null  null: not Prometheus' answer
 */
function caretakerNodeTarget(mixed $j): string|array|null
{
    if (!is_array($j) || ($j['status'] ?? '') !== 'success' || !is_array($j['data']['activeTargets'] ?? null)) {
        return null;
    }
    $found = null;
    foreach ($j['data']['activeTargets'] as $t) {
        if (!is_array($t)) {
            continue;
        }
        $job = (string) ($t['labels']['job'] ?? $t['scrapePool'] ?? '');
        $url = (string) ($t['scrapeUrl'] ?? '');
        if (!preg_match('/node/i', $job) && parse_url($url, PHP_URL_PORT) !== 9100) {
            continue;
        }
        $up = ($t['health'] ?? '') === 'up';
        $target = substr((string) ($t['labels']['instance'] ?? parse_url($url, PHP_URL_HOST) ?? ''), 0, 100);
        if ($found === null || $up && !$found['up']) {
            $found = ['up' => $up, 'target' => $target];
        }
    }
    return $found ?? 'none';
}

/**
 * The team lead's numbers for Prometheus (lib/metrics.php, once a minute):
 * open findings by level as the Dashboard tile counts them — only desks that
 * work here, not in place, not put aside («I know, thanks»); hints too.
 */
function caretakerMetrics(?array $state, array $hired): array
{
    if (!$state) {
        return [];
    }
    $hired = array_flip($hired);
    $open = ['required' => 0, 'recommended' => 0, 'hint' => 0];
    foreach ((array) ($state['checks'] ?? []) as $desk => $list) {
        if (!isset($hired[$desk])) {
            continue;
        }
        foreach ((array) $list as $f) {
            $level = is_array($f) ? (string) ($f['level'] ?? '') : '';
            if (isset($open[$level]) && ($f['ok'] ?? null) !== true && empty($f['acked'])) {
                $open[$level]++;
            }
        }
    }
    return [
        metricsGauge('uso_caretaker_open_findings', 'The team lead\'s open points by level: still to do (required), recommended, good to know (hint) — without what was put aside',
            array_map(fn ($level) => [['level' => $level], $open[$level]], array_keys($open))),
        metricsGauge('uso_caretaker_checked_timestamp_seconds', 'When the team lead last walked through the house (the numbers above are from then)', (int) ($state['time'] ?? 0)),
    ];
}

/**
 * The office's entry in Unraid: its label and where it shows —
 * in the menu bar or under Settings → User Utilities. MENU_NAME and
 * MENU_PLACE in the plugin's .cfg on the flash (defaults aren't written), and
 * right away the header of the page in RAM (src/place.php). Unraid shows it
 * on the next page load.
 */
function caretakerMenuName(string $name, string $place): array
{
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    if (!officeMenuNameValid($name)) {
        throw new Problem('menu_name_bad', ['max' => OFFICE_MENU_MAX]);
    }
    if (!array_key_exists($place, OFFICE_MENU_PLACES)) {
        throw new Problem('bad_request');
    }
    $lines = is_file(OFFICE_PLUGIN_CFG) ? (file(OFFICE_PLUGIN_CFG, FILE_IGNORE_NEW_LINES) ?: []) : [];
    $lines = array_values(array_filter($lines, fn ($l) => !preg_match('/^\s*MENU_(NAME|PLACE)\s*=/', $l)));
    // kept as typed, the language's default too (review 1.81.0, N13): a label equal to today's default would otherwise
    // change with Unraid's language, and the .page in RAM keep the old one until the next boot or install
    $lines[] = 'MENU_NAME="' . $name . '"';
    if ($place !== 'menu') {
        $lines[] = 'MENU_PLACE="' . $place . '"';
    }
    writeAtomic(OFFICE_PLUGIN_CFG, implode("\n", $lines) . "\n", 0644, 0, 0);
    if (!officeMenuPageApply(OFFICE_DIR, $name, $place)) {
        throw new Problem('menu_page_failed');
    }
    logLine("Menu entry: $name ($place)");
    return ['ok' => true, 'name' => $name, 'place' => $place, 'url' => officeMenuUrl($place)];
}

/**
 * «Create system» on his card (std_shares): exactly the standard shares missing and never there right now (looked at
 * again — anything else is refused, nothing made), by Unraid's own «Add Share» (lib/firsthome.php homeMakeAll()).
 */
function caretakerSharesMake(array $asked): array
{
    $fresh = homeFreshNames(homeMissing()['missing']);
    $want = array_values(array_unique($asked));
    sort($want);
    sort($fresh);
    if (!$want || $want !== $fresh) {
        throw new Problem('home_stale');
    }
    $r = homeMakeAll($want);
    foreach ($r['log'] as $line) {
        logLine("Caretaker: $line");
    }
    if (!$r['ok']) {
        throw new Problem($r['error']['key'], $r['error']['params']);
    }
    return ['ok' => true, 'made' => $r['made'], 'state' => caretakerScan()];
}
