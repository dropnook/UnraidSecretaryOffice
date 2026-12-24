<?php
declare(strict_types=1);

/*
 * «Report a problem or a wish…» — the office's reports to its makers (the feedback concept).
 *
 * The page's dialog (core.js Office.reportDialog()) asks the agent twice:
 *   office.report_preview {kind, desk, title, text, name?, lang, browser, error?}
 *       → everything that would be sent, part by part (the user's words, the versions, Unraid's version, the
 *         languages, the team, the desk's last error, the messenger's log lines of that desk — scrubbed), and a token.
 *         The preview is kept in RAM (RUN_DIR/report/<token>.json, 0600) for REPORT_TOKEN_TTL. NO network.
 *   office.report_send {token, kind, desk, title, text, name?, parts}
 *       → exactly the kept preview (the words must be the previewed ones), minus the parts not ticked, POSTed to the
 *         makers' inbox (OFFICE_FEEDBACK_URL, src/place.php — a Cloudflare Worker that opens an issue in a private
 *         GitHub repository) with curl through hostNet(): https only (http only when the plugin's .cfg says
 *         FEEDBACK_URL="http://…" — tests), 20 s, the body from a 0600 file in RAM (never on the command line). One
 *         token sends once: claimed by a rename, a second send of it gets the first one's answer, never a second POST.
 *   office.reports {}
 *       → «Your reports» (data/office/reports.json, 0600) and how many are left for now — each with where it stands
 *         (received | seen | done) and the public issue the makers opened for it, if any. For that it does ONE GET
 *         <inbox>/api/status?ids=<n>,… for the newest REPORT_STATUS_MAX reports not looked at for REPORT_STATUS_EVERY
 *         (the Worker checks they are this office's by the report ID, sent as header X-Office — never the GUID):
 *         curl through hostNet(), https only, REPORT_STATUS_TIMEOUT, address and header in a 0600 config file in RAM.
 *         Only the inbox's numbers and the report ID go along — nothing the user wrote. A failure is silent (the rows
 *         keep what was known). The inbox's numbers stay in reports.json for this; the page never gets them.
 *   office.report_inbox {}
 *       → whether the makers' inbox takes reports right now (open | inbox | closed | unknown, null: no inbox set), so the
 *         dialog says it before anyone writes. For that ONE GET <inbox>/api/health (reportInboxLook()) when the last look
 *         is older than REPORT_INBOX_FRESH — nothing of this server goes along but the office's User-Agent. Nothing else
 *         asks it: only the makers need to know (the owner, 2026-10-21 — the Worker's own daily alarm, the release's and
 *         the nightly run's look). 2026-10-21: the inbox was archived, every report «failed», and nobody knew.
 *   in the background (2026-11-22, reportWatchJob(): php agent.php job report-watch, started by the Team Lead's tick through
 *       atd — never in the tick itself) the same GET for the reports not done and not older than REPORT_WATCH_DAYS, ONE
 *       for the whole office at most every REPORT_WATCH_EVERY (reportWatchDue()), the same fields, nothing more. What
 *       changed — the makers' first answer, a public issue linked, the report done — the Team Lead tells, once each
 *       (reportStatusApply(): `told` per report, seeded silently for reports known before), through officeNotify() and its
 *       gate (event report_answer, normal). «Your reports» shows what it learnt; within REPORT_STATUS_EVERY no GET of its own.
 * Nothing user-written leaves the server without the user's click on «Send». What goes is shown before, in full.
 *
 * The caps: REPORT_CAP_DAY reports in 24 hours per office (2026-10-09; up to 1.47 it was 2 in 7 days), checked
 * here first (reports.json) — the Worker is binding and counts by the report ID: sha256("uso-report:" + GUID), 64 hex,
 * kept in data/office/report-id (0600, made once) — never the tip page's server ID (that one looks up a supporter's name). The Worker answers with its own keys; the
 * office shows only its own words (errors.report_*), never a text the Worker sends.
 *
 * The scrubber (reportScrub()) runs over every log line and the error's params — never over the user's own words
 * (they are theirs, and shown as typed; the preview hints at addresses, mails and tokens in them): control characters
 * out, known secrets (GUIDs, the csrf token, server and report IDs, Emby's API keys, partner and supporter keys) → •••,
 * mails → ‹mail›, paths by their structure (logsNormalizePaths() finds them; /mnt/user/<share>/… keeps Unraid's own
 * shares, every other share → ‹share-N›, every pool but Unraid's default «cache» → ‹pool-N›, the rest → …), the
 * server's domains → ‹domain-N›, names (the server, partners, users, shares, pools and their further devices
 * ‹pool-N›-2 …, Unassigned Devices' mounts) → placeholders, then watchmanScrub() (URLs, secret settings, long tokens) and watchnetScrub() (every
 * address → …, MACs halved), UUIDs. The placeholders' meaning («‹share-1› = Media») is shown in the preview, never sent.
 *
 * Pictures (dropnook/UnraidSecretaryOffice#6): up to REPORT_IMG_COUNT_MAX screenshots. The page hands each one to the
 * web side alone (office.report_image, src/api.php apiReportImageStash(): its magic bytes, ≤ 2 MB, a 0600 file in the
 * RAM inbox officeInboxDir() — never the mailbox, which lies on the pool); the preview names them (`images`: the refs),
 * takes them out of the inbox at once and has each one drawn anew by src/reportimage.php in a process of its own (no
 * metadata, no bytes behind the picture, the longest side ≤ 2560, ≤ 1.5 MB each and ≤ 4 MB together) — kept beside the
 * preview in RAM (RUN_DIR/report/<token>.<n>.img, 0600) until sent or REPORT_TOKEN_TTL is over. Each has its own tick
 * (image1 …); the scrubber can't blank a picture, so a send with one needs `images_checked: true` (the page's required
 * tick «I've looked at the pictures»). They go base64 in the body (`images: [{type, data}]`, `parts` names `images`).
 *
 * Unraid's diagnostics (2026-10-15): only when the user ticks «send Unraid's diagnostics (anonymized)» — never ticked
 * by default, never remembered. The preview (`diagnostics: true`, `diag_wake` after report_diag_asleep) starts Unraid's
 * own tool exactly as Tools → Diagnostics with «Anonymize» does (REPORT_DIAG_BIN without -a — never the full one)
 * through atd into RUN_DIR/report/<token>.diag; in the same job the office goes through it itself (2026-10-21,
 * reportDiagScrub(): every text file and file name with the scrubber's names — shares, pools and their further
 * devices, users, the server's name and domains, devices, /mnt paths below a share, secrets, mails, public addresses;
 * the home network's addresses and the disks' serials stay, as Unraid keeps them) into a clean zip in RAM, Unraid's
 * own deleted. The page asks office.report_diag {token} until it is ready and shows its size, files and what was
 * hidden. A pass that fails (or a zip it didn't make) is never sent: the report goes without. On «Send», with its part ticked:
 * the report first (unchanged — an older inbox never sees anything new), then the zip in a request of its own
 * (reportDiagPost(): POST <inbox>/api/diag); the answer says `diagnostics: sent | off | busy | failed` — the report
 * stands either way. The zip is gone after the send, the dialog's close (drop) or REPORT_TOKEN_TTL (reportTidy()).
 */

require_once dirname(__DIR__, 2) . '/src/reportimage.php';      // shared with the web side (pure functions)

const REPORT_CAP_DAY     = 5;                  // reports per office in 24 hours (2026-11-22, the owner: 5; was 25 — the Worker's CAP_OFFICE_DAY stays the higher backstop)
const REPORT_DAY         = 86400;
const REPORT_TOKEN_TTL   = 600;                // a preview may be sent within 10 minutes
const REPORT_CLOSED_FOR  = 86400;              // the Worker said «closed»: not asked again for a day
const REPORT_KINDS       = ['bug', 'wish', 'question'];
const REPORT_PARTS       = ['versions', 'unraid', 'language', 'team', 'error', 'log'];     // what the user may untick
const REPORT_IMAGE_PARTS = ['image1', 'image2', 'image3'];                                // … and each picture (REPORT_IMG_COUNT_MAX)
const REPORT_TITLE_MAX   = 100;                // characters
const REPORT_TEXT_MAX    = 4096;               // bytes (UTF-8)
const REPORT_TEXT_MIN    = 10;                 // characters
const REPORT_NAME_MAX    = 40;                 // characters: a forum name — the page no longer asks for one (1.45), the mailbox still takes it
const REPORT_LOG_LINES   = 40;                 // the desk's lines …
const REPORT_LOG_OWN     = 10;                 // … and the agent's own (its start, errors, PHP warnings)
const REPORT_LOG_MAX     = 16384;              // bytes of the log part
const REPORT_LINE_MAX    = 400;                // characters of a line
const REPORT_LOG_READ    = 2 * 1024 * 1024;    // at most this much of agent.log (and .1) is read, from the end
const REPORT_BODY_MAX    = 24576;              // the Worker's limit for a request (without its pictures)
const REPORT_IMG_RAM_MAX = 16 * 1024 * 1024;   // all previews' pictures in RAM together: the oldest go first
const REPORT_SEND_TIMEOUT = 20;                // seconds for a send …
const REPORT_SEND_TIMEOUT_IMAGES = 90;         // … and for one with pictures (≤ ~5.5 MB up)
const REPORT_DIAG_PART   = 'diagnostics';      // the part «Unraid's diagnostics» (only when the user asked for them)
const REPORT_DIAG_BIN    = '/usr/local/sbin/diagnostics';   // Unraid's own; without -a: anonymized (Tools → Diagnostics)
const REPORT_DIAG_MAX    = 10 * 1024 * 1024;   // bytes of the zip (the Worker's DIAG_MAX)
const REPORT_DIAG_WAIT   = 600;                // seconds a collection may take before it counts as failed
const REPORT_DIAG_FILES  = 500;                // names shown at most
const REPORT_DIAG_TIMEOUT = 180;               // seconds for its upload (10 MB on a slow line)
const REPORT_DIAG_SCRUB_TIME = 180;            // seconds the office's own pass over them may take (within REPORT_DIAG_WAIT)
const REPORT_DIAG_UNPACKED_MAX = 160 * 1024 * 1024;   // bytes they may come to unpacked (in the pass's memory, never on a disk)
const REPORT_DIAG_MEMORY = '768M';             // the pass's PHP memory: the clean zip is made in memory
const REPORT_KEEP        = 50;                 // «Your reports»: the newest kept
const REPORT_STATUS_MAX     = 10;          // «Your reports»: where the newest this many stand is asked (the Worker's batch) …
const REPORT_STATUS_EVERY   = 3600;        // … each at most once an hour …
const REPORT_STATUS_TIMEOUT = 8;           // … in one GET of at most this many seconds
const REPORT_STATUSES       = ['received', 'seen', 'done'];
// 2026-11-22 (the owner: «the office learns it by itself and the Team Lead tells»): the background look
const REPORT_WATCH_EVERY    = 6 * 3600;    // ONE GET at most this often for the whole office (the Worker's per-IP cap never near) …
const REPORT_WATCH_DAYS     = 30;          // … for its reports not done and not older than this many days …
const REPORT_WATCH_TICK     = 600;         // … the Team Lead's tick looks whether it is due at most this often (a read of reports.json)
const REPORT_WATCH_TITLE    = 60;          // characters of a report's title in a notification
const REPORT_INBOX_FRESH    = 600;         // the makers' inbox: the dialog asks anew when the last look is older (the Worker's own look is as old) …
const REPORT_INBOX_TIMEOUT  = 5;           // … in one GET /api/health of at most this many seconds
const REPORT_INBOX_STATES   = ['open', 'inbox', 'github', 'closed', 'unknown'];
// the Worker's /api/health problems that mean no report gets in (its ready()): the inbox takes nothing, as for inbox_*
const REPORT_INBOX_NOT_READY = ['GITHUB_TOKEN', 'ID_SALT', 'FEEDBACK_KV', 'INBOX_REPO'];
// the public issue a report became — only one of the office's public repository, never anything else the Worker says
const REPORT_PUBLIC_RE      = '#^https://github\.com/dropnook/UnraidSecretaryOffice/issues/([0-9]{1,9})$#D';
const REPORT_LANGS       = ['en', 'de', 'it', 'fr', 'es'];
// Unraid's own shares and the office's: they stay in paths; every other share is the user's and becomes ‹share-N›
const REPORT_SHARES_KEPT = ['appdata', 'system', 'domains', 'isos', 'UnraidSecretaryOffice'];
const REPORT_HOSTS_KEPT  = ['github.com', 'api.github.com'];
// Unraid's default pool name says nothing about anybody: it stays (cache, cache2 …) — every other pool is ‹pool-N›
const REPORT_POOLS_KEPT  = ['cache'];
// domains that name nobody: the makers', Unraid's, the big services' a log names (a server's own domain is ‹domain-N›)
const REPORT_DOMAINS_KEPT = ['github.com', 'unraid.net', 'lime-technology.com', 'dropnook.app', 'docker.com', 'docker.io', 'ghcr.io'];
const REPORT_TLDS_LOCAL  = ['local', 'lan', 'home', 'internal', 'localdomain', 'localhost', 'intranet', 'arpa', 'test', 'invalid', 'example'];

/*
 * Which lines of agent.log are a desk's: its labels (the start of the text after the time) and «<desk id>:» (the
 * agent's own lines about a desk: its start, tick or checks failing). Desks tag their lines by habit; tests/run.php
 * testReport keeps this complete — every logLine() in agent/desks/<id>*.php (and the libraries that write for a desk)
 * starts with one of that desk's labels. Ms. Snapshotini's Deleted:/Released:/Renamed: stay as they are (the night
 * watchman reads them, their shape is his interface).
 */
const REPORT_LOG_LABELS = [
    'office'    => ['Agent ', 'Error: ', 'PHP: ', 'Office: ', 'Metrics: ', 'Mailbox: ', 'The ', 'No doorbell', 'Created the data folder', 'Created the share',
                    'New agent code', 'Could not ', 'agent.json ', 'Notifications: '],
    'caretaker' => ['Caretaker: ', 'Partner offices: ', 'USO network: ', 'Menu entry: ', 'Notifications: ', 'Let go: '],
    'snapshot'  => ['Ms. Snapshotini: ', 'Snapshot schedules: ', 'Snapshot scan', 'Deleted: ', 'Released: ', 'Renamed: ', 'Held: '],
    'backup'    => ['Backup: ', 'Mr. Backup: '],
    'restore'   => ['Mr. Restori'],
    'jack'      => ['Jack Streamer: ', 'Jack Emby: '],      // «Jack Emby:» his lines from before 1.64.1
    'moverelli' => ['Ms. Moverelli: '],
    'logs'      => ['Ms. Protocolli: '],
    'cleanup'   => ['Dustdevil', 'cleanup: ', 'Measured '],
    'watchman'  => ['Night watchman: '],
    'advisor'   => ['Consultant: '],
    'fanboy'    => ['Fanboy: '],
    'hippocrash' => ['Dr. Hippocrash: '],
];
// the agent's own lines that go with every desk's: its starts and stops, errors, PHP warnings
const REPORT_LOG_OWN_LABELS = ['Agent started', 'Agent stopped', 'Error: ', 'PHP: '];

/** The office's actions the agent answers itself (agent.php handle(): «office.<action>») */
function officeAgentActions(): array
{
    return [
        'report_preview' => fn (array $r): array => reportPreview($r),
        'report_send'    => fn (array $r): array => reportSend($r),
        'report_diag'    => fn (array $r): array => reportDiagAnswer($r),
        'reports'        => fn (array $r): array => reportsAnswer(),
        'report_inbox'   => fn (array $r): array => ['ok' => true, 'inbox' => reportInboxLook(REPORT_INBOX_FRESH)['state'] ?? null],
        'supporter_claim' => fn (array $r): array => supporterClaim($r),     // lib/supporter.php: the key a tip made
        'jobs'           => fn (array $r): array => ['ok' => true, 'jobs' => officeJobs()],     // lib/jobs.php: the Dashboard tile's running jobs
    ];
}

function reportsFile(array $ctx = []): string
{
    return $ctx['reports'] ?? OFFICE_PRIVATE . '/reports.json';
}

function reportRunDir(array $ctx = []): string
{
    return $ctx['run_dir'] ?? RUN_DIR . '/report';
}

// ===================================================================== the report ID

/**
 * This office's report ID: sha256("uso-report:" + upper(GUID)) — regGUID, else flashGUID; neither: random — kept in
 * data/office/report-id (0600) from the first time on, so it stays when the stick changes. Never the tip page's server
 * ID (sha256 of "uso-supporter:" + GUID): that one is a lookup key for a supporter's name.
 */
function reportId(array $ctx = []): string
{
    $file = $ctx['report_id_file'] ?? OFFICE_PRIVATE . '/report-id';
    $kept = trim((string) @file_get_contents($file, false, null, 0, 200));
    if (!is_link($file) && preg_match('/^[0-9a-f]{64}$/D', $kept)) {
        return $kept;
    }
    $guid = reportGuid($ctx['var_ini'] ?? '/var/local/emhttp/var.ini');
    $id = $guid !== null ? hash('sha256', 'uso-report:' . strtoupper($guid)) : bin2hex(random_bytes(32));
    try {
        if (is_dir(dirname($file)) && !is_link(dirname($file))) {
            writeAtomic($file, "$id\n", 0600, WEB_UID, WEB_UID);
        }
    } catch (Throwable) {
        // not kept: the same GUID makes the same ID next time
    }
    return $id;
}

/** The GUID the licence is registered to, else the flash's; null when var.ini names none */
function reportGuid(string $varIni): ?string
{
    $var = @parse_ini_file($varIni, false, INI_SCANNER_RAW) ?: [];
    foreach (['regGUID', 'flashGUID'] as $k) {
        $guid = trim((string) ($var[$k] ?? ''), " \"'");
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{2,62}[A-Za-z0-9]$/D', $guid)) {
            return $guid;
        }
    }
    return null;
}

// ===================================================================== what the scrubber knows

/**
 * What must not leave the server, collected once per preview from files the office reads anyway (all on the flash,
 * in RAM or in the data folder — no disk woken): secrets (→ •••), the server's names, partners, users, shares and pools
 * (→ placeholders, numbered by their sorted order, so the same in every line). $ctx: the tests' own files.
 *
 * @return array{secrets: list<string>, names: array<string, array{0: string, 1: bool}>, shares: array<string, string>, pools: array<string, string>}
 */
function reportKnow(array $ctx = []): array
{
    $var = @parse_ini_file($ctx['var_ini'] ?? '/var/local/emhttp/var.ini', false, INI_SCANNER_RAW) ?: [];
    $secrets = [];
    foreach (['regGUID', 'flashGUID', 'tpmGUID', 'csrf_token'] as $k) {
        $secrets[] = trim((string) ($var[$k] ?? ''), " \"'");
    }
    $guid = reportGuid($ctx['var_ini'] ?? '/var/local/emhttp/var.ini');
    if ($guid !== null) {
        $sid = strtoupper(substr(hash('sha256', 'uso-supporter:' . strtoupper($guid)), 0, 16));
        $secrets[] = $sid;
        $secrets[] = implode('-', str_split($sid, 4));       // the tip page's server ID, as the page shows it
    }
    $secrets[] = reportId($ctx);
    $supporter = readJson($ctx['supporter'] ?? OFFICE_PRIVATE . '/supporter.json') ?? [];
    $secrets[] = is_string($supporter['key'] ?? null) ? $supporter['key'] : '';      // a file from before 1.48
    foreach ((array) ($supporter['keys'] ?? []) as $k) {
        $secrets[] = is_array($k) && is_string($k['key'] ?? null) ? $k['key'] : '';
    }
    foreach ((array) ($supporter['codes'] ?? []) as $c) {                              // the claim codes (one-time)
        $secrets[] = is_array($c) && is_string($c['code'] ?? null) ? $c['code'] : '';
    }
    foreach ((array) ((readJson($ctx['jack_settings'] ?? DATA_DIR . '/mediacache/mediacache_settings.json') ?? [])['instances'] ?? []) as $i) {
        $secrets[] = is_array($i) && is_string($i['api_key'] ?? null) ? $i['api_key'] : '';
    }

    // names: [placeholder, case-insensitive?]
    $names = [];
    $host = $ctx['hostname'] ?? hostname();
    $ident = readCfg($ctx['ident'] ?? '/boot/config/ident.cfg');
    foreach ([$host, $ident['NAME'] ?? '', strtok($host, '.') ?: ''] as $n) {
        if (is_string($n) && mb_strlen($n) >= 2) {
            $names[$n] = ['‹server›', true];
        }
    }
    $partners = [];
    $partnerDir = $ctx['partner_dir'] ?? DATA_DIR . '/partner';
    foreach (['pairs.json' => 'pairs', 'tickets.json' => 'tickets', 'ticket-pairs.json' => 'pairs'] as $file => $list) {
        foreach ((array) ((readJson("$partnerDir/$file") ?? [])[$list] ?? []) as $p) {
            if (!is_array($p)) {
                continue;
            }
            foreach (['name', 'address'] as $k) {
                if (is_string($p[$k] ?? null) && $p[$k] !== '' && !filter_var($p[$k], FILTER_VALIDATE_IP)) {
                    $partners[$p[$k]] = true;
                }
            }
            foreach (['my_key', 'their_key', 'key', 'pub_key', 'host_keys'] as $k) {
                foreach ((array) ($p[$k] ?? []) as $v) {
                    if (is_string($v)) {
                        $secrets[] = $v;
                        foreach (preg_split('/\s+/', $v) ?: [] as $word) {      // an ssh key's base64 part on its own
                            $secrets[] = strlen($word) >= 20 ? $word : '';
                        }
                    }
                }
            }
        }
    }
    $partnerNames = array_keys($partners);
    sort($partnerNames, SORT_STRING);
    foreach ($partnerNames as $i => $n) {
        $names[$n] ??= ['‹partner-' . ($i + 1) . '›', true];
    }
    // a test's $ctx names its files: one it doesn't name isn't read (never the test server's own)
    $cfg = static function (string $key, string $real, bool $sections = false) use ($ctx): array {
        $f = $ctx[$key] ?? (isset($ctx['var_ini']) ? '' : $real);
        return $f === '' ? [] : readCfg($f, $sections);
    };
    $users = [];
    foreach (@file($ctx['passwd'] ?? '/boot/config/passwd', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = explode(':', $line);
        if (count($f) >= 3 && ctype_digit($f[2]) && (int) $f[2] >= 1000 && $f[0] !== 'nobody' && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{1,31}$/D', $f[0])) {
            $users[] = $f[0];
        }
    }
    // the Unraid Connect account's name (its mail goes as ‹mail› anyway)
    $connect = $cfg('connect', '/boot/config/plugins/dynamix.my.servers/myservers.cfg', true)['remote']['username'] ?? '';
    if (is_string($connect) && preg_match('/^[\p{L}\p{N}_.-]{2,64}$/uD', $connect) && !in_array($connect, $users, true)) {
        $users[] = $connect;
    }
    sort($users, SORT_STRING);
    foreach ($users as $i => $n) {
        $names[$n] ??= ['‹user-' . ($i + 1) . '›', false];
    }

    // every share: its .cfg on the flash, and shares.ini (Unraid's list in RAM — also a share without a .cfg)
    $all = [];
    foreach (glob(($ctx['shares_dir'] ?? '/boot/config/shares') . '/*.cfg') ?: [] as $f) {
        $all[basename($f, '.cfg')] = true;
    }
    foreach ($cfg('shares_ini', '/var/local/emhttp/shares.ini', true) as $section => $v) {
        $all[(string) (is_array($v) && is_string($v['name'] ?? null) ? $v['name'] : $section)] = true;
    }
    $shares = array_values(array_filter(array_map('strval', array_keys($all)), fn (string $n): bool => $n !== '' && !in_array($n, REPORT_SHARES_KEPT, true)));
    sort($shares, SORT_STRING);
    $shareMap = [];
    foreach ($shares as $i => $n) {
        $shareMap[$n] = '‹share-' . ($i + 1) . '›';
    }
    $pools = [];
    foreach (glob(($ctx['pools_dir'] ?? '/boot/config/pools') . '/*.cfg') ?: [] as $f) {
        $pools[basename($f, '.cfg')] = true;
    }
    $mounts = $ctx['mounts'] ?? array_column(mountTable(), 'mount');
    foreach ($mounts as $m) {
        if (preg_match('#^/mnt/([^/]+)$#D', (string) $m, $x) && !preg_match('/^(disk\d+|user0?|disks|remotes|addons|rootshare)$/D', $x[1])) {
            $pools[$x[1]] = true;
        }
    }
    $pools = array_keys(array_filter($pools, fn ($ok, $n) => $n !== '' && !in_array((string) $n, REPORT_POOLS_KEPT, true), ARRAY_FILTER_USE_BOTH));
    sort($pools, SORT_STRING);
    $poolMap = [];
    foreach ($pools as $i => $n) {
        $poolMap[(string) $n] = '‹pool-' . ($i + 1) . '›';
    }
    // Unassigned Devices' mount points (a disk's or a remote share's name the user gave it)
    $devices = [];
    foreach ($mounts as $m) {
        if (preg_match('#^/mnt/(?:disks|remotes)/([^/]+)$#D', (string) $m, $x)) {
            $devices[$x[1]] = true;
        }
    }
    $devices = array_map('strval', array_keys($devices));
    sort($devices, SORT_STRING);
    foreach ($devices as $i => $n) {
        $names[$n] ??= ['‹device-' . ($i + 1) . '›', false];
    }
    foreach ($shareMap + $poolMap as $n => $as) {
        if (mb_strlen((string) $n) >= 2) {
            $names[(string) $n] ??= [$as, false];
        }
    }
    // Unraid's diagnostics name a share by its first and last letter with dashes between (one per byte): back to its
    // placeholder — or ‹share› when two shares look alike; the office's and Unraid's own shares as they are
    $masks = [];
    foreach (array_keys($all) as $n) {
        $n = (string) $n;
        if (strlen($n) >= 3) {
            $masks[$n[0] . str_repeat('-', strlen($n) - 2) . $n[-1]][] = $shareMap[$n] ?? $n;
        }
    }
    $masks = array_map(fn (array $as): string => count(array_unique($as)) === 1 ? $as[0] : '‹share›', $masks);
    // the server's domains: its addresses (Unraid Connect's, Tailscale's, a certificate's, the local TLD) → ‹domain-N›
    $hosts = [$ident['LOCAL_TLD'] ?? '', $ident['DOMAIN'] ?? ''];
    $nginx = $cfg('nginx_ini', '/var/local/emhttp/nginx.ini');
    foreach (['NGINX_LANFQDN', 'NGINX_LANFQDN6', 'NGINX_WANFQDN', 'NGINX_WANFQDN6', 'NGINX_CERTNAME', 'NGINX_TAILSCALEFQDN', 'NGINX_LANMDNS'] as $k) {
        $hosts[] = $nginx[$k] ?? '';
    }
    $hosts[] = (string) parse_url((string) ($nginx['NGINX_DEFAULTURL'] ?? ''), PHP_URL_HOST);
    $certs = $ctx['certs_dir'] ?? (isset($ctx['var_ini']) ? '' : '/boot/config/ssl/certs');
    foreach ($certs === '' ? [] : (glob("$certs/*.pem") ?: []) as $pem) {
        $x = function_exists('openssl_x509_parse') && is_file($pem) && !is_link($pem) && filesize($pem) < 65536 ? @openssl_x509_parse((string) @file_get_contents($pem)) : false;
        if (is_array($x)) {
            $hosts[] = (string) ($x['subject']['CN'] ?? '');
            foreach (explode(',', (string) ($x['extensions']['subjectAltName'] ?? '')) as $alt) {
                $hosts[] = preg_match('/^\s*DNS:(.+)$/', $alt, $a) ? $a[1] : '';
            }
        }
    }
    $domains = [];
    foreach ($hosts as $h) {
        if (is_string($h) && ($base = reportDomainBase($h)) !== null) {
            $domains[$base] = true;
        }
    }
    $domains = array_map('strval', array_keys($domains));
    sort($domains, SORT_STRING);
    $domainMap = [];
    foreach ($domains as $i => $n) {
        $domainMap[$n] = '‹domain-' . ($i + 1) . '›';
    }
    $secrets = array_values(array_unique(array_filter($secrets, fn ($s) => is_string($s) && strlen($s) >= 6)));
    usort($secrets, fn ($a, $b) => strlen($b) <=> strlen($a));       // a longer secret before a part of it
    return ['secrets' => $secrets, 'names' => $names, 'shares' => $shareMap, 'pools' => $poolMap, 'masks' => $masks, 'domains' => $domainMap];
}

/**
 * The part of a host name that names its owner (lower case), null when none does: example.com of nas.example.com
 * (example.co.uk of a.example.co.uk), <hash>.myunraid.net of Unraid Connect's addresses, <tailnet>.ts.net of
 * Tailscale's; a local name (tower.local, fritz.box, home.arpa …), an address and the makers' hosts never
 */
function reportDomainBase(string $host): ?string
{
    $h = (string) preg_replace('/^\*\./', '', strtolower(trim($host, " \t.\"'")));
    if (!preg_match('/^[a-z0-9-]{1,63}(?:\.[a-z0-9-]{1,63}){1,10}$/D', $h) || filter_var($h, FILTER_VALIDATE_IP)) {
        return null;
    }
    $l = explode('.', $h);
    $n = count($l);
    $two = $l[$n - 2] . '.' . $l[$n - 1];
    if (in_array($l[$n - 1], REPORT_TLDS_LOCAL, true) || in_array($two, ['home.arpa', 'fritz.box'], true) || ctype_digit($l[$n - 1])) {
        return null;
    }
    if (in_array($two, ['myunraid.net', 'ts.net'], true)) {
        return $n >= 3 ? $l[$n - 3] . ".$two" : null;
    }
    if (in_array($two, REPORT_DOMAINS_KEPT, true)) {
        return null;
    }
    $k = strlen($l[$n - 1]) === 2 && in_array($l[$n - 2], ['co', 'com', 'org', 'net', 'ac', 'gov', 'edu', 'or', 'ne'], true) ? 3 : 2;
    return $n >= $k ? implode('.', array_slice($l, -$k)) : null;
}

// ===================================================================== the scrubber

/**
 * A line (or a value) as a report may carry it — see the head of this file. Idempotent: scrubbing twice is once.
 * $seen collects what was hidden: placeholder → the name (for the preview only, never sent).
 *
 * @param array<string, string> $seen
 */
function reportScrub(string $s, array $know, ?array &$seen = null): string
{
    $seen ??= [];
    $s = (string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $s);       // first: a secret split by one would slip through
    if (preg_match('//u', $s) !== 1) {
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');                    // invalid bytes become «?»
    }
    $s = advisorScrub(reportNoUnicodeControls($s), $know['secrets']);
    $s = (string) preg_replace('/\b(?:tskey|hskey)-[A-Za-z0-9_-]+/', '‹key›', $s);        // a tailnet's auth key (the USO network), whatever its length
    $s = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', '‹mail›', $s);
    // paths: found as Ms. Protocolli finds them, each replaced by what its structure may keep — through a stand-in
    // (\x01n\x02, no slash) so the finder's later rules never meet a path it has already put right
    $paths = [];
    $s = logsNormalizePaths($s, function (string $p, string $kind) use (&$paths, $know, &$seen): string {
        $paths[] = reportPath($p, $kind, $know, $seen);
        return "\x01" . (count($paths) - 1) . "\x02";
    });
    $s = (string) preg_replace_callback('/\x01(\d+)\x02/', fn (array $m): string => $paths[(int) $m[1]] ?? '', $s);
    $s = reportNames(reportDomains($s, $know, $seen), $know, $seen);
    $s = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '<uuid>', $s);
    $s = watchmanScrub($s);
    $s = reportAddresses(watchnetScrub($s, []));
    return mb_strimwidth($s, 0, REPORT_LINE_MAX, '…', 'UTF-8');
}

/**
 * Every IP address → … — also where watchnetScrub() lets one pass: at a sentence's end («from 10.0.0.5.»), with a port, and
 * IPv6 written short («fd00::1», «[fe80::1]»); only what is an address (a time like 17:02:11 is none)
 */
function reportAddresses(string $s, bool $publicOnly = false): string
{
    // $publicOnly (the diagnostics, as Unraid does): the home network's addresses stay, the internet's go
    $hide = static fn (string $ip, int $flags): bool => (bool) filter_var($ip, FILTER_VALIDATE_IP, $flags | ($publicOnly ? FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE : 0));
    $s = (string) preg_replace_callback('/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?!\w|\.\d)/', fn (array $m): string => $hide($m[0], 0) ? '…' : $m[0], $s);
    return (string) preg_replace_callback('/(?<![\w:.])[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?:%\w+)?(?![\w:])/',
        fn (array $m): string => $hide((string) preg_replace('/%\w+$/', '', $m[0]), FILTER_FLAG_IPV6) ? '…' : $m[0], $s);
}

/** Is it a placeholder already (‹share-1›, ‹pool›, …)? */
function reportPlaceholder(string $s): bool
{
    return (bool) preg_match('/^‹[a-z]+(?:-\d+)?›$/uD', $s) || $s === '…';
}

/**
 * A path as the report may name it, by its structure: /mnt/<user|user0|diskN|pool>/<share>/… keeps Unraid's own shares
 * (REPORT_SHARES_KEPT), a pool → ‹pool-N›, another share → ‹share-N›, what lies below → …; /mnt/addons keeps only the
 * office's; the plugins' folders keep the plugin's name; system folders (/usr, /etc, /proc …) stay; a dataset
 * pool/share@snapshot keeps the office's own snapshot names; a URL its scheme and an allowed host; anything else <path>.
 *
 * @param array<string, string> $seen
 */
function reportPath(string $p, string $kind, array $know, array &$seen): string
{
    if ($kind === 'samba') {
        return '<path>';
    }
    if (preg_match('~^[a-z][a-z0-9+.-]{1,15}://~i', $p)) {
        return reportUrl($p);
    }
    $share = function (string $n) use ($know, &$seen): string {
        if (in_array($n, REPORT_SHARES_KEPT, true) || reportPlaceholder($n)) {
            return $n;
        }
        if (isset($know['shares'][$n])) {
            $seen[$know['shares'][$n]] = $n;
            return $know['shares'][$n];
        }
        return '…';
    };
    $pool = function (string $n) use ($know, &$seen): ?string {
        if (reportPlaceholder($n) || in_array($n, REPORT_POOLS_KEPT, true)) {
            return $n;
        }
        if (isset($know['pools'][$n])) {
            $seen[$know['pools'][$n]] = $n;
            return $know['pools'][$n];
        }
        return null;
    };
    if (str_starts_with($p, '/')) {
        $parts = explode('/', substr($p, 1));
        $more = static fn (int $from): string => count($parts) > $from && implode('', array_slice($parts, $from)) !== '' ? '/…' : '';
        $top = $parts[0];
        if ($top === 'mnt') {
            $root = $parts[1] ?? '';
            if ($root === '') {
                return '/mnt';
            }
            if (in_array($root, ['disks', 'remotes', 'rootshare'], true)) {
                return "/mnt/$root" . $more(2);
            }
            if ($root === 'addons') {
                $own = ($parts[2] ?? '') === 'UnraidSecretaryOffice';
                return '/mnt/addons' . ($own ? '/UnraidSecretaryOffice' . $more(3) : $more(2));
            }
            if (!preg_match('/^(user0?|disk\d+)$/D', $root)) {
                $root = $pool($root) ?? '‹pool›';
            }
            if (!isset($parts[2]) || $parts[2] === '') {
                return "/mnt/$root";
            }
            return "/mnt/$root/" . $share($parts[2]) . $more(3);
        }
        if ($top === 'boot' || $top === 'usr') {
            $plugin = $top === 'boot' ? ['config', 'plugins'] : ['local', 'emhttp', 'plugins'];
            $n = count($plugin);
            if (array_slice($parts, 1, $n) === $plugin && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $parts[$n + 1] ?? '')) {
                return "/$top/" . implode('/', $plugin) . '/' . $parts[$n + 1] . $more($n + 2);
            }
            return $top === 'usr' ? $p : '/boot' . $more(1);
        }
        if (in_array($top, ['etc', 'proc', 'sys', 'dev', 'run'], true)
            || ($top === 'var' && in_array($parts[1] ?? '', ['log', 'run', 'local'], true))) {
            return $p;                  // the system's own folders: the same on every Unraid
        }
        return '<path>';
    }
    // a dataset: pool/share[/…][@snapshot]
    [$path, $snap] = array_pad(explode('@', $p, 2), 2, null);
    $parts = explode('/', $path);
    $root = $pool($parts[0]);
    if ($root === null) {
        return '<path>';
    }
    $out = $root . (isset($parts[1]) && $parts[1] !== '' ? '/' . $share($parts[1]) : '') . (count($parts) > 2 ? '/…' : '');
    if ($snap !== null) {
        $out .= '@' . (preg_match('/^(?:uso|unraidbackup)-[A-Za-z0-9-]{1,80}$/D', $snap) ? $snap : '…');
    }
    return $out;
}

/** A URL: its scheme and host — github.com and its API as they are, any other host ‹host›; nothing of the path */
function reportUrl(string $url): string
{
    if (!preg_match('~^([a-z][a-z0-9+.-]{1,15})://(?:[^/@\s]*@)?(\[[^\]]*\]|[^/:?#\s]*)(?::\d+)?(.*)$~iD', $url, $m)) {
        return '<path>';
    }
    $host = in_array(strtolower($m[2]), REPORT_HOSTS_KEPT, true) || reportPlaceholder($m[2]) ? $m[2] : '‹host›';
    return strtolower($m[1]) . "://$host" . ($m[3] !== '' && $m[3] !== '/' ? '/…' : '');
}

/**
 * Known names (the server, partners, users, shares, pools, devices) → their placeholders, as whole words (a name glued
 * to letters, digits, «_», «-», a placeholder's ‹›, or «.» and a letter — «backup.sh» for a share «backup» — stays; the
 * server's and partners' names also before a dot or a number: «tower.local», «Tower-2» — avahi's when the name is taken). A pool's further devices (hive2, hive3 … in
 * disks.ini) are its placeholder and their number: ‹pool-1›-2.
 *
 * @param array<string, string> $seen
 */
function reportNames(string $s, array $know, array &$seen): string
{
    $names = $know['names'];
    if (!$names) {
        return $s;
    }
    $pools = $know['pools'] ?? [];
    $keys = array_map('strval', array_keys($names));
    usort($keys, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $alt = implode('|', array_map(fn (string $n): string => $names[$n][1]
        ? '(?i:' . preg_quote($n, '/') . ')(?![\p{L}\p{N}_›]|-[^\d])'
        : preg_quote($n, '/') . (isset($pools[$n]) ? '(?:[2-9]|[1-9][0-9])?' : '') . '(?![\p{L}\p{N}_\-›]|\.[\p{L}\p{N}])', $keys));
    $lower = [];
    foreach ($names as $n => $v) {
        $lower[mb_strtolower((string) $n)] ??= $v[1] ? $v[0] : null;
    }
    return (string) preg_replace_callback('/(?<![\p{L}\p{N}_\-‹]|[\p{L}\p{N}]\.)(?:' . $alt . ')/u',
        function (array $m) use ($names, $lower, $pools, &$seen): string {
            $as = $names[$m[0]][0] ?? $lower[mb_strtolower($m[0])] ?? null;
            if ($as === null && preg_match('/^(.+?)([0-9]+)$/sD', $m[0], $slot) && isset($pools[$slot[1]])) {
                $as = $pools[$slot[1]] . '-' . $slot[2];         // a pool's further device
            }
            $as ??= '…';
            $seen[$as] ??= $m[0];
            return $as;
        }, $s);
}

/** The server's domains (reportDomainBase()) with every host below them → ‹domain-N› */
function reportDomains(string $s, array $know, array &$seen): string
{
    $domains = $know['domains'] ?? [];
    if (!$domains) {
        return $s;
    }
    $keys = array_map('strval', array_keys($domains));
    usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a));
    $alt = implode('|', array_map(fn (string $d): string => preg_quote($d, '/'), $keys));
    return (string) preg_replace_callback('/(?<![\p{L}\p{N}_.\-])(?:[\p{L}\p{N}\-]+\.)*(' . $alt . ')(?![\p{L}\p{N}_\-]|\.[\p{L}\p{N}])/iu',
        function (array $m) use ($domains, &$seen): string {
            $as = $domains[strtolower($m[1])] ?? '‹domain›';
            $seen[$as] ??= strtolower($m[1]);
            return $as;
        }, $s);
}

// ===================================================================== the desk's log lines

/** A desk's labels in agent.log (REPORT_LOG_LABELS) and «<desk id>:» */
function reportLabels(string $desk): array
{
    $labels = REPORT_LOG_LABELS[$desk] ?? [];
    if ($desk !== 'office') {
        $labels[] = "$desk: ";
    }
    return $labels;
}

/** The label a line's text starts with, or null */
function reportLabelOf(string $text, array $labels): ?string
{
    foreach ($labels as $l) {
        if (str_starts_with($text, $l)) {
            return $l;
        }
    }
    return null;
}

/**
 * The last ≤ $n lines of a desk in the messenger's log (agent.log, then agent.log.1 — at most REPORT_LOG_READ bytes
 * of both, from the end) and ≤ REPORT_LOG_OWN of the agent's own (its starts, errors, PHP warnings), in their order.
 * As they are: reportLog() scrubs them.
 *
 * @return list<string>
 */
function reportLogLines(string $desk, int $n = REPORT_LOG_LINES, ?string $log = null): array
{
    $log ??= AGENT_LOG;
    $n = max(0, min($n, REPORT_LOG_LINES));
    $labels = reportLabels($desk);
    $ownMax = $desk === 'office' ? 0 : REPORT_LOG_OWN;
    $mine = $own = [];
    $budget = REPORT_LOG_READ;
    $seq = 0;
    foreach ([$log, "$log.1"] as $file) {
        if (count($mine) >= $n && count($own) >= $ownMax || $budget <= 0) {
            break;
        }
        [$lines, $read] = reportLogTail($file, $budget);
        $budget -= $read;
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $seq++;
            if (count($mine) >= $n && count($own) >= $ownMax) {
                break;
            }
            $text = preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d  /', $lines[$i]) ? substr($lines[$i], 21) : null;
            if ($text === null) {
                continue;
            }
            if (count($mine) < $n && reportLabelOf($text, $labels) !== null) {
                $mine[$seq] = $lines[$i];
            } elseif (count($own) < $ownMax && reportLabelOf($text, REPORT_LOG_OWN_LABELS) !== null) {
                $own[$seq] = $lines[$i];
            }
        }
    }
    $all = $mine + $own;
    krsort($all);           // counted from the end: the highest is the oldest
    return array_values($all);
}

/**
 * The last $max bytes of a file as lines (the first, cut one dropped when the file is longer), and how many bytes were read
 *
 * @return array{0: list<string>, 1: int}
 */
function reportLogTail(string $file, int $max): array
{
    clearstatcache(true, $file);
    if (is_link($file) || !is_file($file)) {
        return [[], 0];
    }
    $size = (int) @filesize($file);
    $h = @fopen($file, 'r');
    if (!$h) {
        return [[], 0];
    }
    $from = max(0, $size - $max);
    fseek($h, $from);
    $text = (string) stream_get_contents($h, $max);
    fclose($h);
    $lines = explode("\n", rtrim($text, "\n"));
    if ($from > 0) {
        array_shift($lines);
    }
    return [array_values(array_filter($lines, fn ($l) => $l !== '')), strlen($text)];
}

/**
 * The log part: a desk's lines scrubbed (the time and the desk's label stay as they are — they are the office's own
 * words), ≤ REPORT_LINE_MAX characters each, ≤ REPORT_LOG_MAX bytes together (the oldest go first)
 *
 * @param array<string, string> $seen
 */
function reportLog(string $desk, array $know, array &$seen, ?string $log = null): string
{
    $out = [];
    $labels = array_merge(reportLabels($desk), REPORT_LOG_OWN_LABELS);
    foreach (reportLogLines($desk, REPORT_LOG_LINES, $log) as $line) {
        $head = substr($line, 0, 21);
        $text = substr($line, 21);
        $label = reportLabelOf($text, $labels) ?? '';
        $out[] = $head . $label . reportScrub(substr($text, strlen($label)), $know, $seen);
    }
    while ($out && strlen(implode("\n", $out)) > REPORT_LOG_MAX) {
        array_shift($out);
    }
    return implode("\n", $out);
}

// ===================================================================== the request's fields

/**
 * The user's words of a request, read strictly (never cast): kind, desk, title, text, name. A wrong type or an unknown
 * kind or desk: bad_request; too long: bad_request (the page keeps within the limits); empty title or a text shorter
 * than REPORT_TEXT_MIN: report_incomplete.
 *
 * @return array{kind: string, desk: string, title: string, text: string, name: string}
 */
function reportWords(array $r): array
{
    $str = static function (string $field, bool $lines) use ($r): string {
        $v = $r[$field] ?? null;
        if ($v === null) {
            return '';
        }
        if (!is_string($v) || strlen($v) > 2 * REPORT_TEXT_MAX || preg_match('//u', $v) !== 1) {
            throw new Problem('bad_request');
        }
        $v = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $v);
        $v = (string) preg_replace($lines ? '/[\x00-\x09\x0b-\x1f\x7f]/' : '/[\x00-\x1f\x7f]+/', $lines ? '' : ' ', $v);
        return trim(reportNoUnicodeControls($v));
    };
    $kind = $str('kind', false);
    $desk = $str('desk', false);
    if (!in_array($kind, REPORT_KINDS, true) || ($desk !== 'office' && !isset(desks()[$desk]))) {
        throw new Problem('bad_request');
    }
    $title = $str('title', false);
    $text = $str('text', true);
    $name = $str('name', false);
    if (mb_strlen($title) > REPORT_TITLE_MAX || strlen($text) > REPORT_TEXT_MAX || mb_strlen($name) > REPORT_NAME_MAX) {
        throw new Problem('bad_request');
    }
    if ($title === '' || mb_strlen($text) < REPORT_TEXT_MIN) {
        throw new Problem('report_incomplete', ['min' => REPORT_TEXT_MIN]);
    }
    return ['kind' => $kind, 'desk' => $desk, 'title' => $title, 'text' => $text, 'name' => $name];
}

/** Without C1 controls, bidi overrides and isolates, line and paragraph separators (the Worker refuses them) */
function reportNoUnicodeControls(string $s): string
{
    return (string) preg_replace('/[\x{80}-\x{9f}\x{2028}\x{2029}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $s);
}

/** The desk's last error as the page saw it: {key, params?, at?} — or null; anything malformed: bad_request */
function reportErrorField(array $r): ?array
{
    $e = $r['error'] ?? null;
    if ($e === null) {
        return null;
    }
    if (!is_array($e) || !is_string($e['key'] ?? null) || !preg_match('/^[a-z0-9_.]{1,64}$/D', $e['key'])) {
        throw new Problem('bad_request');
    }
    $params = $e['params'] ?? [];
    if (!is_array($params) || count($params) > 8 || ($params && array_is_list($params))) {
        throw new Problem('bad_request');
    }
    $out = [];
    foreach ($params as $k => $v) {
        if (!is_string($k) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $k) || !(is_string($v) || is_int($v) || is_float($v) || is_bool($v) || $v === null)
            || (is_string($v) && strlen($v) > 1000)) {
            throw new Problem('bad_request');
        }
        $out[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
    }
    $at = $e['at'] ?? null;
    if ($at !== null && (!is_int($at) || $at < 0)) {
        throw new Problem('bad_request');
    }
    return ['key' => $e['key'], 'params' => $out, 'at' => $at];
}

/** A language of the request: two letters ('' when absent); $known: one of the office's five */
function reportLangField(array $r, string $field, bool $known): string
{
    $v = optText($r, $field);
    if ($v !== '' && (!preg_match('/^[a-z]{2}$/D', $v) || ($known && !in_array($v, REPORT_LANGS, true)))) {
        throw new Problem('bad_request');
    }
    return $v;
}

/** The parts the user left ticked: a list of REPORT_PARTS, REPORT_IMAGE_PARTS and REPORT_DIAG_PART, each once; anything else bad_request */
function reportPartsField(array $r): array
{
    $all = array_merge(REPORT_PARTS, REPORT_IMAGE_PARTS, [REPORT_DIAG_PART]);
    $v = $r['parts'] ?? null;
    if (!is_array($v) || !array_is_list($v) || count($v) > count($all)) {
        throw new Problem('bad_request');
    }
    foreach ($v as $p) {
        if (!is_string($p) || !in_array($p, $all, true)) {
            throw new Problem('bad_request');
        }
    }
    if (count(array_unique($v)) !== count($v)) {
        throw new Problem('bad_request');
    }
    return $v;
}

// ===================================================================== reports.json and the caps

/**
 * data/office/reports.json: {"v":1, "reports":[{number, url, kind, title, desk, sent, rid, status?, public?, checked?}],
 * "closed_until": null|<time>} — status/public/checked: where the report stood when last asked (reportStatusRefresh());
 * what a reader doesn't know (other keys, entries of another shape) is kept as it stood (a tolerant writer).
 */
function reportsRead(array $ctx = []): array
{
    $j = readJson(reportsFile($ctx)) ?? [];
    $j['v'] = 1;
    $j['reports'] = is_array($j['reports'] ?? null) && array_is_list($j['reports']) ? $j['reports'] : [];
    $j['closed_until'] = is_int($j['closed_until'] ?? null) ? $j['closed_until'] : null;
    return $j;
}

/** An entry in exactly the shape this office writes */
function reportEntryValid(mixed $e): bool
{
    return is_array($e) && is_int($e['number'] ?? null) && $e['number'] > 0 && is_string($e['url'] ?? null)
        && in_array($e['kind'] ?? null, REPORT_KINDS, true) && is_string($e['title'] ?? null) && is_string($e['desk'] ?? null)
        && is_int($e['sent'] ?? null)
        // where it stood (reportStatusRefresh()): each optional, but only in the shape written
        && (!array_key_exists('status', $e) || in_array($e['status'], REPORT_STATUSES, true))
        && (!array_key_exists('checked', $e) || is_int($e['checked']))
        && (!array_key_exists('public', $e) || $e['public'] === null || reportPublic($e['public']) === $e['public']);
}

/** A public issue in exactly the shape kept and shown: {number, url} of the office's public repository — else null */
function reportPublic(mixed $p): ?array
{
    if (!is_array($p) || !is_string($p['url'] ?? null) || !preg_match(REPORT_PUBLIC_RE, $p['url'], $m)
        || !is_int($p['number'] ?? null) || (string) $p['number'] !== $m[1]) {
        return null;
    }
    return ['number' => $p['number'], 'url' => $p['url']];
}

function reportsWrite(array $j, array $ctx = []): void
{
    $file = reportsFile($ctx);
    if (!is_dir(dirname($file)) || is_link(dirname($file))) {
        throw new Problem('office_storage');
    }
    $valid = array_keys(array_filter($j['reports'], 'reportEntryValid'));
    foreach (array_slice($valid, 0, max(0, count($valid) - REPORT_KEEP)) as $i) {
        unset($j['reports'][$i]);           // the oldest of ours go; entries of another shape stay
    }
    $j['reports'] = array_values($j['reports']);
    writeAtomic($file, jsonEncode($j), 0600, WEB_UID, WEB_UID);
}

/**
 * The cap as this office counts it: n sent in the last 24 hours, left, and when the next may go (null: now)
 *
 * @return array{n: int, left: int, cap: int, next: ?int}
 */
function reportCap(array $j, int $now): array
{
    $sent = [];
    foreach ($j['reports'] as $e) {
        if (reportEntryValid($e) && $e['sent'] > $now - REPORT_DAY && $e['sent'] <= $now + 300) {
            $sent[] = $e['sent'];
        }
    }
    sort($sent);
    $n = count($sent);
    $next = $n >= REPORT_CAP_DAY ? $sent[$n - REPORT_CAP_DAY] + REPORT_DAY : null;
    return ['n' => $n, 'left' => max(0, REPORT_CAP_DAY - $n), 'cap' => REPORT_CAP_DAY, 'next' => $next];
}

/**
 * «Your reports» for the dialog: the newest first — each with where it stands (status: received | seen | done, absent
 * while unknown) and its public issue ({number, url}, only the office's public repository) —, and the cap. Never the
 * private inbox's number or link: those stay in reports.json for asking the Worker.
 */
function reportsAnswer(array $ctx = []): array
{
    $now = $ctx['now'] ?? time();
    $j = reportStatusRefresh(reportsRead($ctx), $now, $ctx);
    $list = [];
    foreach (array_reverse(array_values(array_filter($j['reports'], 'reportEntryValid'))) as $e) {
        $row = ['kind' => $e['kind'], 'title' => $e['title'], 'desk' => $e['desk'], 'sent' => $e['sent']];
        if (isset($e['status'])) {
            $row['status'] = $e['status'];
        }
        if (($pub = reportPublic($e['public'] ?? null)) !== null) {
            $row['public'] = $pub;
        }
        $list[] = $row;
    }
    return ['ok' => true, 'reports' => $list, 'closed' => ($j['closed_until'] ?? 0) > $now] + reportCap($j, $now);
}

/**
 * Where the newest REPORT_STATUS_MAX reports stand, asked of the Worker for those not looked at within
 * REPORT_STATUS_EVERY and still worth asking (reportAskable(): not done, at most REPORT_WATCH_DAYS old — the background
 * look asks the same, so after it the dialog asks nothing within the hour) — one GET for all (reportStatusAsk()). Each asked one gets `checked` (also when the ask failed:
 * at most one try an hour); one the Worker answered gets `status` and `public` — one it left out (not this office's,
 * gone) keeps what it had. Written back only when something was asked; a write that fails is no failure. No inbox
 * (FEEDBACK_URL / OFFICE_FEEDBACK_URL empty): nothing asked, nothing written.
 */
function reportStatusRefresh(array $j, int $now, array $ctx = []): array
{
    $due = [];
    foreach (array_reverse(array_keys($j['reports'])) as $i) {
        $e = $j['reports'][$i];
        if (!reportEntryValid($e)) {
            continue;
        }
        if (count($due) >= REPORT_STATUS_MAX) {
            break;
        }
        $checked = $e['checked'] ?? null;
        // 2026-11-22: only what can still change — not done, not older than REPORT_WATCH_DAYS (the background look's rule)
        $due[$i] = reportAskable($e, $now) && ($checked === null || $checked <= $now - REPORT_STATUS_EVERY || $checked > $now + 300);
    }
    $ask = array_keys(array_filter($due));
    $base = $ctx['url'] ?? officeFeedbackUrl();
    if (!$ask || $base === '') {
        return $j;
    }
    $answer = reportStatusAsk(array_map(fn ($i) => $j['reports'][$i]['number'], $ask), ['url' => $base] + $ctx);
    // what changed is kept as told without telling: the user is looking at it right now (2026-11-22)
    reportStatusApply($j, $ask, $answer, $now);
    try {
        reportsWrite($j, $ctx);
    } catch (Throwable) {
        // not kept: asked again next time
    }
    return $j;
}

/**
 * GET <inbox>/api/status?ids=<n>,… with the report ID as header X-Office: curl through hostNet() (no shell), address
 * and header in a 0600 curl config file in RAM (never on the command line), https only (http only when the plugin's
 * .cfg says FEEDBACK_URL="http://…" — tests), REPORT_STATUS_TIMEOUT, no redirects, at most 64 KB back. Nothing else
 * of this server goes along.
 *
 * @param int[] $numbers the inbox's numbers
 * @return array<int, array{status: string, public: ?array}> per number the Worker answered — [] on any failure
 */
function reportStatusAsk(array $numbers, array $ctx = []): array
{
    $base = $ctx['url'] ?? officeFeedbackUrl();
    $numbers = array_values(array_unique(array_filter($numbers, fn ($n) => is_int($n) && $n > 0 && $n < 1000000000)));
    $dir = reportRunDir($ctx);
    if ($base === '' || !$numbers || !reportRunDirReady($dir)) {
        return [];
    }
    $file = "$dir/status." . bin2hex(random_bytes(6)) . '.curl';
    $old = umask(0177);
    $h = @fopen($file, 'x');
    umask($old);
    $config = 'url = "' . $base . '/api/status?ids=' . implode(',', array_slice($numbers, 0, REPORT_STATUS_MAX)) . "\"\n"
        . 'header = "X-Office: ' . reportId($ctx) . "\"\n";
    if (!$h || @fwrite($h, $config) !== strlen($config) || !fclose($h)) {
        @unlink($file);
        return [];
    }
    try {
        [$exit, $out] = hostNet(['curl', '-s', '-S', '-m', (string) REPORT_STATUS_TIMEOUT, '--proto', str_starts_with($base, 'http://') ? '=http' : '=https',
            '--max-redirs', '0', '--max-filesize', '65536', '-H', 'Accept: application/json',
            '-A', 'UnraidSecretaryOffice/' . AGENT_VERSION, '-w', '\n%{http_code}', '-K', $file], REPORT_STATUS_TIMEOUT + 5);
    } catch (Throwable) {
        return [];
    } finally {
        @unlink($file);
    }
    return reportStatusAnswer($exit, $out, $numbers);
}

/**
 * The Worker's 200 {ok: true, reports: [{number, state: open|closed, answered, public: {number, url, state}|null}]} in the
 * office's words: closed → done; open and answered or with a public issue → seen; open → received. A public issue only
 * of the office's public repository (REPORT_PUBLIC_RE). Only numbers that were asked; anything else → [].
 *
 * @return array<int, array{status: string, public: ?array}>
 */
function reportStatusAnswer(int $exit, string $out, array $asked): array
{
    $cut = strrpos(rtrim($out), "\n");
    $code = (int) substr(rtrim($out), $cut === false ? 0 : $cut + 1);
    if ($exit !== 0 || $code !== 200 || $cut === false) {
        return [];
    }
    $body = json_decode(substr($out, 0, $cut), true, 8);
    if (!is_array($body) || ($body['ok'] ?? null) !== true || !is_array($body['reports'] ?? null) || !array_is_list($body['reports'])) {
        return [];
    }
    $got = [];
    foreach ($body['reports'] as $r) {
        if (!is_array($r) || !is_int($r['number'] ?? null) || !in_array($r['number'], $asked, true)
            || !in_array($r['state'] ?? null, ['open', 'closed'], true)) {
            continue;
        }
        $public = reportPublic($r['public'] ?? null);
        // the inbox issue is closed once decided (the decision as its comment). With a public issue the work goes on there:
        // «done» only when that one is closed (2026-10-10: #12 → #14 still open). Without one the closed inbox issue is
        // the end (explained, answered, nothing to build): «done» (the same evening: #13). Open but answered: «seen».
        $status = $public !== null
            ? ((($r['public']['state'] ?? null) === 'closed') ? 'done' : 'seen')
            : ($r['state'] === 'closed' ? 'done' : (($r['answered'] ?? null) === true ? 'seen' : 'received'));
        // 2026-11-22: what changed is told (reportStatusApply()) — answered, the time of the last answer, closed
        $updated = $r['updated'] ?? null;
        $got[$r['number']] = ['status' => $status, 'public' => $public, 'answered' => ($r['answered'] ?? null) === true,
            'updated' => is_int($updated) || (is_string($updated) && preg_match('/^[0-9A-Za-z:.+ -]{1,40}$/D', $updated)) ? $updated : null];
    }
    return $got;
}

/**
 * What a report's last told state was ({answered, updated, public: its number, done}) — in exactly that shape, else null
 * (a report known before 2026-11-22: seeded silently at its first look)
 *
 * @return array{answered: bool, updated: int|string|null, public: ?int, done: bool}|null
 */
function reportTold(mixed $t): ?array
{
    if (!is_array($t) || !is_bool($t['answered'] ?? null) || !is_bool($t['done'] ?? null) || !array_key_exists('updated', $t) || !array_key_exists('public', $t)
        || !($t['updated'] === null || is_int($t['updated']) || is_string($t['updated'])) || !($t['public'] === null || is_int($t['public']))) {
        return null;
    }
    return ['answered' => $t['answered'], 'updated' => $t['updated'], 'public' => $t['public'], 'done' => $t['done']];
}

/** A report's state as it is told: nothing yet (a report just sent) */
const REPORT_TOLD_NOTHING = ['answered' => false, 'updated' => null, 'public' => null, 'done' => false];

/**
 * The Worker's answers onto the reports asked ($ask: their indexes): each gets `checked`; one it answered its status, public
 * issue, answered and updated (kept, never a reason to tell: GitHub moves it for any edit) — and what changed since it was
 * last told: the makers answered (answered became true: the first comment), a public issue linked (appeared or another
 * one), the report done (the office's «done»: the inbox closed, or with a public issue that one closed). A report without a
 * `told` (known before 2026-11-22) is seeded with what is now, nothing told. `told` follows every look, also one that
 * tells nothing (a public issue gone and back is told again).
 *
 * @return list<array{index: int, kinds: list<string>, title: string, public: ?array}> what changed, for telling
 */
function reportStatusApply(array &$j, array $ask, array $answer, int $now): array
{
    $changes = [];
    foreach ($ask as $i) {
        $e = &$j['reports'][$i];
        $e['checked'] = $now;
        $got = $answer[$e['number']] ?? null;
        if ($got !== null) {
            $e['status'] = $got['status'];
            $e['public'] = $got['public'];
            $e['answered'] = $got['answered'];
            $e['updated'] = $got['updated'];
            $is = ['answered' => $got['answered'], 'updated' => $got['updated'], 'public' => $got['public']['number'] ?? null, 'done' => $got['status'] === 'done'];
            $was = reportTold($e['told'] ?? null);
            if ($was !== null) {
                $kinds = [];
                if ($is['public'] !== null && $is['public'] !== $was['public']) {
                    $kinds[] = 'public';
                }
                // only the first answer: the Worker's `updated` is the inbox issue's updated_at, which GitHub moves for every
                // label, title edit, close and the Worker's own edit (the diagnostics' link) — never a sign of a new answer
                if ($is['answered'] && !$was['answered']) {
                    $kinds[] = 'answered';
                }
                if ($is['done'] && !$was['done']) {
                    $kinds[] = 'done';
                }
                if ($kinds) {
                    $changes[] = ['index' => $i, 'kinds' => $kinds, 'title' => $e['title'], 'public' => $got['public']];
                }
            }
            $e['told'] = $is;
        }
        unset($e);
    }
    return $changes;
}

/** A report still worth asking about: not done, not older than REPORT_WATCH_DAYS (both looks, 2026-11-22) */
function reportAskable(array $e, int $now): bool
{
    return ($e['status'] ?? null) !== 'done' && $e['sent'] > $now - REPORT_WATCH_DAYS * 86400;
}

/**
 * The background look's due reports (their indexes, the newest first, at most REPORT_STATUS_MAX): none when the office
 * asked in the background within REPORT_WATCH_EVERY (`watched`; a clock set back counts as due); else its reports not
 * done, not older than REPORT_WATCH_DAYS and not looked at within REPORT_STATUS_EVERY (the dialog's own look counts)
 *
 * @return list<int>
 */
function reportWatchDue(array $j, int $now): array
{
    $watched = is_int($j['watched'] ?? null) ? $j['watched'] : null;
    if ($watched !== null && $watched > $now - REPORT_WATCH_EVERY && $watched <= $now + 300) {
        return [];
    }
    $due = [];
    foreach (array_reverse(array_keys($j['reports'])) as $i) {
        $e = $j['reports'][$i];
        if (count($due) >= REPORT_STATUS_MAX) {
            break;
        }
        if (!reportEntryValid($e) || !reportAskable($e, $now)) {
            continue;
        }
        $checked = $e['checked'] ?? null;
        if ($checked === null || $checked <= $now - REPORT_STATUS_EVERY || $checked > $now + 300) {
            $due[] = $i;
        }
    }
    return $due;
}

/**
 * The background look (php agent.php job report-watch, one at a time: a flock in RAM): the due reports asked in ONE GET
 * (reportStatusAsk()), `watched` set (a failure too: tried again at the next due time, silent), what changed kept as told
 * — written first, then told: never twice, a notice that can't be written isn't sent. No inbox, nothing due: nothing.
 */
function reportWatchJob(array $ctx = []): int
{
    $now = $ctx['now'] ?? time();
    $dir = reportRunDir($ctx);
    if (($ctx['url'] ?? officeFeedbackUrl()) === '' || !reportRunDirReady($dir)) {
        return 0;
    }
    $lock = @fopen("$dir/watch.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 0;
    }
    $j = reportsRead($ctx);
    $ask = reportWatchDue($j, $now);
    if (!$ask) {
        return 0;
    }
    $answer = reportStatusAsk(array_map(fn ($i) => $j['reports'][$i]['number'], $ask), $ctx);
    $j['watched'] = $now;
    $changes = reportStatusApply($j, $ask, $answer, $now);
    try {
        reportsWrite($j, $ctx);
    } catch (Throwable $e) {
        reportLogLine('Office: the reports\' look could not be kept: ' . $e->getMessage(), $ctx);
        return 1;
    }
    foreach ($changes as $c) {
        $sent = ($ctx['tell'] ?? 'reportWatchTell')($c);
        reportLogLine('Office: the makers\' news on a report (' . implode(', ', $c['kinds']) . ') — ' . ($sent ? 'told' : 'could not tell') . ' Unraid\'s notifications', $ctx);
    }
    return 0;
}

/**
 * The Team Lead tells a report's news (one notification, normal, event report_answer, behind the centre's gate): a public
 * issue linked, else the makers answered, else done — with «Your reports» to open (#/reports) and the public issue's link
 */
function reportWatchTell(array $c): bool
{
    $lang = officeNotifyLang();
    $kind = in_array('public', $c['kinds'], true) ? 'public' : (in_array('answered', $c['kinds'], true) ? 'answered' : 'done');
    $title = mb_strlen($c['title']) > REPORT_WATCH_TITLE ? rtrim(mb_substr($c['title'], 0, REPORT_WATCH_TITLE - 1)) . '…' : $c['title'];
    $params = ['title' => $title, 'number' => (string) ($c['public']['number'] ?? ''), 'url' => (string) ($c['public']['url'] ?? '')];
    return officeNotify(
        officeNotifyText('caretaker', "notify.report_{$kind}_subject", $params, $lang),
        officeNotifyText('caretaker', "notify.report_{$kind}_description", $params, $lang),
        'normal',
        officeNotifyText('caretaker', 'notify.report_message', $params, $lang)
            . ($c['public'] !== null ? "\n" . officeNotifyText('caretaker', 'notify.report_public_link', $params, $lang) : ''),
        officeNotifyLink('#/reports'),
        'caretaker',
        'report_answer',
    );
}

/** A link to an issue the Worker answered — only https://github.com/<owner>/<repo>/issues/<n>; anything else '' */
function reportIssueUrl(mixed $url): string
{
    return is_string($url) && preg_match('#^https://github\.com/[A-Za-z0-9_.-]{1,100}/[A-Za-z0-9_.-]{1,100}/issues/[0-9]{1,9}$#D', $url) ? $url : '';
}

// ===================================================================== the preview

/**
 * office.report_preview: everything that would be sent, part by part, kept in RAM under a new token. No network.
 * The answer: {token, ttl, parts: {versions, unraid, language, team, error?, log}, ticked: [the parts ticked by default],
 * id (the report ID's start, shown), hidden ({placeholder: name} — shown, never sent), hints (what the user's own text
 * seems to hold: address, mail, token), «Your reports»' cap and closed}.
 */
function reportPreview(array $r, array $ctx = []): array
{
    $now = $ctx['now'] ?? time();
    $words = reportWords($r);
    $error = reportErrorField($r);
    $lang = reportLangField($r, 'lang', true);
    $browser = reportLangField($r, 'browser', false);
    $refs = reportImageRefs($r);
    $diag = ($r['diagnostics'] ?? null) === null ? false : boolField($r, 'diagnostics');
    $wake = ($r['diag_wake'] ?? null) === null ? false : boolField($r, 'diag_wake');
    $know = $ctx['know'] ?? reportKnow($ctx);
    $seen = [];

    $versions = ['office' => AGENT_VERSION];
    if (in_array($words['desk'], ['backup', 'restore'], true) && ($engine = reportEngineVersion($ctx)) !== null) {
        $versions['engine'] = $engine;
    }
    $parts = [
        'versions' => $versions,
        'unraid'   => reportUnraidVersion($ctx),
        'language' => ['lang' => $lang, 'browser' => $browser],
        'team'     => $ctx['hired'] ?? staffHired(),
    ];
    sort($parts['team'], SORT_STRING);
    if ($error !== null) {
        foreach ($error['params'] as $k => $v) {
            $error['params'][$k] = mb_strimwidth(reportScrub($v, $know, $seen), 0, 300, '…', 'UTF-8');      // the Worker's limit
        }
        $parts['error'] = $error;
    }
    $parts['log'] = reportLog($words['desk'], $know, $seen, $ctx['log'] ?? null);
    $ticked = array_values(array_filter(array_keys($parts), fn ($p) => $p !== 'log' || $words['kind'] === 'bug'));
    if ($parts['log'] === '') {
        $ticked = array_values(array_diff($ticked, ['log']));
    }

    $dir = reportRunDir($ctx);
    $token = bin2hex(random_bytes(16));
    // the pictures leave the inbox now, whatever comes of them
    $pictures = reportImagesTake($refs, $ctx['inbox'] ?? officeInboxDir());
    if (!reportRunDirReady($dir)) {
        throw new Problem('office_storage');
    }
    reportTidy($dir, $now, $ctx);
    $images = reportImagesPrepare($pictures, $dir, $token);
    unset($pictures);
    $kept = ['time' => $now, 'words' => $words, 'rid' => bin2hex(random_bytes(16)), 'report_id' => reportId($ctx), 'parts' => $parts];
    if ($images) {
        $kept['images'] = $images;
        $ticked = array_merge($ticked, array_slice(REPORT_IMAGE_PARTS, 0, count($images)));
    }
    try {
        if ($diag) {
            $kept['diagnostics'] = reportDiagStart($dir, $token, $wake, $now, $ctx);
            $ticked[] = REPORT_DIAG_PART;
        }
        writeAtomic("$dir/$token.json", jsonEncode($kept), 0600, 0, 0);
    } catch (Throwable $e) {
        reportImagesDrop($dir, $token);
        reportDiagDrop($dir, $token, $ctx);
        throw $e;
    }

    $hints = [];
    $text = $words['title'] . "\n" . $words['text'];
    if (reportAddresses(watchnetScrub($text, [])) !== $text) {
        $hints[] = 'address';
    }
    if (preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', $text)) {
        $hints[] = 'mail';
    }
    if (preg_match('/[A-Za-z0-9_+=-]{28,}/', $text)) {
        $hints[] = 'token';
    }
    ksort($seen, SORT_NATURAL);
    $j = reportsRead($ctx);
    $answer = ['ok' => true, 'token' => $token, 'ttl' => REPORT_TOKEN_TTL, 'parts' => $parts, 'ticked' => $ticked,
               'id' => substr($kept['report_id'], 0, 8), 'hidden' => (object) $seen, 'hints' => $hints,
               'closed' => ($j['closed_until'] ?? 0) > $now] + reportCap($j, $now);
    if ($images) {
        // what each picture became (the page shows its own copy beside it: the same picture, the pixels unchanged
        // but for the size); never the bytes — they stay in RAM here
        $answer['images'] = array_map(fn (array $i): array => ['type' => $i['type'], 'width' => $i['width'], 'height' => $i['height'],
            'bytes' => $i['bytes'], 'scaled' => $i['scaled']], $images);
    }
    if ($diag) {
        $answer['diagnostics'] = ['state' => 'running'];     // the page asks office.report_diag until it isn't
    }
    return $answer;
}

// ===================================================================== the pictures

/** The preview's `images`: absent → none; else a list of ≤ REPORT_IMG_COUNT_MAX distinct inbox refs (32 hex) */
function reportImageRefs(array $r): array
{
    $v = $r['images'] ?? null;
    if ($v === null) {
        return [];
    }
    if (!is_array($v) || !array_is_list($v)) {
        throw new Problem('bad_request');
    }
    if (count($v) > REPORT_IMG_COUNT_MAX) {
        throw new Problem('report_images_many', ['n' => REPORT_IMG_COUNT_MAX]);
    }
    foreach ($v as $ref) {
        if (!is_string($ref) || !preg_match('/^[0-9a-f]{32}$/D', $ref)) {
            throw new Problem('bad_request');
        }
    }
    if (count(array_unique($v)) !== count($v)) {
        throw new Problem('bad_request');
    }
    return $v;
}

/**
 * The pictures the web side left in the RAM inbox for this preview: each a plain 0600 file of ours (no link, one name)
 * in a folder of ours only, ≤ REPORT_IMG_IN_MAX bytes — every one removed at once, usable or not. One missing (the
 * inbox swept it, another preview took it): report_image_gone.
 *
 * @return list<string>
 */
function reportImagesTake(array $refs, string $inbox): array
{
    if (!$refs) {
        return [];
    }
    $me = function_exists('posix_geteuid') ? posix_geteuid() : 0;
    clearstatcache();
    $d = @lstat($inbox);
    $dirOk = $d && ($d['mode'] & 0170000) === 0040000 && $d['uid'] === $me && ($d['mode'] & 0077) === 0;
    $out = [];
    $missing = null;
    foreach ($refs as $n => $ref) {
        $file = "$inbox/$ref.image";
        $st = @lstat($file);
        $ok = $dirOk && $st && ($st['mode'] & 0170000) === 0100000 && $st['uid'] === $me && ($st['mode'] & 0077) === 0 && $st['nlink'] === 1
            && $st['size'] <= REPORT_IMG_IN_MAX;
        $raw = $ok ? @file_get_contents($file, false, null, 0, REPORT_IMG_IN_MAX + 1) : false;
        if ($st) {
            @unlink($file);
        }
        if (!is_string($raw) || $raw === '') {
            $missing ??= $n + 1;
            continue;
        }
        $out[] = $raw;
    }
    if ($missing !== null) {
        throw new Problem('report_image_gone', ['n' => $missing]);
    }
    return $out;
}

/**
 * Each picture drawn anew by src/reportimage.php in a process of its own (`php -n`, its own memory limit, 60 s): kept as
 * RUN_DIR/report/<token>.<n>.img (0600). Their share of the bytes: ≤ REPORT_IMG_OUT_MAX each, ≤ REPORT_IMG_TOTAL_MAX
 * together. One refused: all of this preview's go, and the page says which (n) and why.
 *
 * @param list<string> $pictures
 * @return list<array{type: string, width: int, height: int, bytes: int, sha256: string, scaled: bool}>
 */
function reportImagesPrepare(array $pictures, string $dir, string $token): array
{
    if (!$pictures) {
        return [];
    }
    $max = min(REPORT_IMG_OUT_MAX, intdiv(REPORT_IMG_TOTAL_MAX, count($pictures)));
    $images = [];
    foreach ($pictures as $i => $bytes) {
        $n = $i + 1;
        $in = "$dir/$token.$n.in";
        $out = "$dir/$token.$n.img";
        @unlink($in);
        @unlink($out);
        try {
            $old = umask(0177);
            $h = @fopen($in, 'x');
            umask($old);
            if (!$h || @fwrite($h, $bytes) !== strlen($bytes) || !fclose($h)) {
                throw new Problem('office_storage');
            }
            [, $stdout] = run([PHP_BINARY, '-n', '-d', 'memory_limit=' . REPORT_IMG_MEMORY, '-d', 'display_errors=stderr', '-d', 'max_execution_time=0',
                dirname(__DIR__, 2) . '/src/reportimage.php', $in, $out, (string) $max], 60);
            $a = json_decode(trim((string) strrchr("\n" . trim($stdout), "\n")), true);
            if (!is_array($a) || ($a['ok'] ?? null) !== true) {
                $key = is_array($a) && in_array($a['key'] ?? null, ['report_image_type', 'report_image_big', 'report_image_bad', 'office_storage'], true) ? $a['key'] : 'report_image_bad';
                throw new Problem($key, ['n' => $n]);
            }
            clearstatcache(true, $out);
            $data = is_file($out) && !is_link($out) ? (string) @file_get_contents($out, false, null, 0, REPORT_IMG_OUT_MAX + 1) : '';
            $type = reportImageType($data);
            if ($data === '' || strlen($data) > $max || strlen($data) !== ($a['bytes'] ?? -1) || $type !== ($a['type'] ?? null)
                || !in_array($type, ['png', 'jpeg'], true) || hash('sha256', $data) !== ($a['sha256'] ?? '')
                || !is_int($a['width'] ?? null) || !is_int($a['height'] ?? null)) {
                throw new Problem('report_image_bad', ['n' => $n]);
            }
            $images[] = ['type' => $type, 'width' => $a['width'], 'height' => $a['height'], 'bytes' => strlen($data), 'sha256' => $a['sha256'],
                         'scaled' => ($a['scaled'] ?? false) === true];
        } catch (Throwable $e) {
            @unlink($in);
            reportImagesDrop($dir, $token);
            throw $e;
        }
        @unlink($in);
    }
    return $images;
}

/** A preview's pictures in RAM gone (sent, refused, stale) */
function reportImagesDrop(string $dir, string $token): void
{
    foreach (glob("$dir/$token.*.{img,in}", GLOB_BRACE) ?: [] as $f) {
        if (preg_match('/^[0-9a-f]{32}\.[1-9]\.(?:img|in)$/D', basename($f))) {
            @unlink($f);
        }
    }
}

/**
 * The bytes of a kept preview's picture n (1 …) as previewed — the same length and hash, else null
 */
function reportImageKept(string $dir, string $token, array $kept, int $n): ?string
{
    $meta = $kept['images'][$n - 1] ?? null;
    $file = "$dir/$token.$n.img";
    if (!is_array($meta) || is_link($file) || !is_file($file)) {
        return null;
    }
    $data = (string) @file_get_contents($file, false, null, 0, REPORT_IMG_OUT_MAX + 1);
    return strlen($data) === ($meta['bytes'] ?? -1) && hash('sha256', $data) === ($meta['sha256'] ?? '') ? $data : null;
}

/** The backup engine's version (backup/lib/common.sh UB_VERSION), or null */
function reportEngineVersion(array $ctx = []): ?string
{
    $text = (string) @file_get_contents($ctx['common_sh'] ?? OFFICE_DIR . '/backup/lib/common.sh', false, null, 0, 8192);
    return preg_match('/^UB_VERSION="(\d{1,4}(?:\.\d{1,4}){1,3})"$/m', $text, $m) ? $m[1] : null;
}

/** Unraid's version (/etc/unraid-version), a beta's suffix too (7.2.0-rc.1) — '' when unknown */
function reportUnraidVersion(array $ctx = []): string
{
    $text = (string) @file_get_contents($ctx['unraid_version'] ?? '/etc/unraid-version', false, null, 0, 512);
    return preg_match('/version="?(\d{1,4}(?:\.\d{1,4}){1,3}(?:[-+][0-9A-Za-z.-]{1,24})?)"?\s*$/m', $text, $m) ? $m[1] : '';
}

/** RUN_DIR/report: a folder of root's own (0700), never through a link */
function reportRunDirReady(string $dir): bool
{
    clearstatcache(true, $dir);
    if (!file_exists($dir) && !is_link($dir)) {
        @mkdir($dir, 0700, true);
        clearstatcache(true, $dir);
    }
    $st = @lstat($dir);
    $me = function_exists('posix_geteuid') ? posix_geteuid() : 0;
    return $st !== false && ($st['mode'] & 0170000) === 0040000 && $st['uid'] === $me && ($st['mode'] & 0077) === 0;
}

/**
 * Previews older than their time and what a send left go (a sent token's answer stays an hour); pictures as soon as
 * their preview can't be sent any more, and the oldest while all of them together hold more than REPORT_IMG_RAM_MAX
 */
function reportTidy(string $dir, int $now, array $ctx = []): void
{
    foreach (glob("$dir/*.{json,sending,sent,body}", GLOB_BRACE) ?: [] as $f) {
        if (is_file($f) && !is_link($f) && (int) @filemtime($f) < $now - 3600) {
            @unlink($f);
        }
    }
    $pictures = [];
    foreach (glob("$dir/*.{img,in}", GLOB_BRACE) ?: [] as $f) {
        $st = @lstat($f);
        if (!$st) {
            continue;
        }
        if (($st['mode'] & 0170000) !== 0100000 || $st['mtime'] < $now - REPORT_TOKEN_TTL - 60) {
            @unlink($f);
            continue;
        }
        $pictures[$f] = [$st['mtime'], $st['size']];
    }
    // diagnostics no preview can send any more (a run still collecting is stopped)
    foreach (glob("$dir/*.diag", GLOB_ONLYDIR) ?: [] as $d) {
        $run = readJson("$d/run.json");
        $started = is_array($run) && is_int($run['started'] ?? null) ? $run['started'] : (int) @filemtime($d);
        if ($started < $now - REPORT_TOKEN_TTL - REPORT_DIAG_WAIT && preg_match('/^([0-9a-f]{32})\.diag$/D', basename($d), $m)) {
            reportDiagDrop($dir, $m[1], $ctx);
        }
    }
    uasort($pictures, fn ($a, $b) => $a[0] <=> $b[0]);
    $total = array_sum(array_column($pictures, 1));
    foreach ($pictures as $f => [, $size]) {
        if ($total <= REPORT_IMG_RAM_MAX) {
            break;
        }
        @unlink($f);
        $total -= $size;
    }
}

// ===================================================================== Unraid's diagnostics

/** A preview's diagnostics folder: RUN_DIR/report/<token>.diag (0700) — run.json, the zip, done, list.json */
function reportDiagDir(string $dir, string $token): string
{
    return "$dir/$token.diag";
}

/**
 * The preview asked for Unraid's diagnostics: Unraid's own tool, anonymized (no -a), handed to atd (it outlives the
 * agent and never blocks its loop: ~10 s on a small server, minutes on a large one). Refused before anything runs: the
 * tool missing (report_diag_missing), another preview's still collecting (report_diag_busy), and — the tool reads every
 * disk's SMART data — a sleeping disk without the user's «wake them» (report_diag_asleep {n}).
 */
function reportDiagStart(string $dir, string $token, bool $wake, int $now, array $ctx = []): array
{
    $bin = $ctx['diag_bin'] ?? REPORT_DIAG_BIN;
    if (!is_file($bin) || !is_executable($bin)) {
        throw new Problem('report_diag_missing');
    }
    $asleep = array_keys(array_filter($ctx['asleep'] ?? sleepingDisks()));
    if ($asleep && !$wake) {
        throw new Problem('report_diag_asleep', ['n' => count($asleep)]);
    }
    foreach (glob("$dir/*.diag", GLOB_ONLYDIR) ?: [] as $other) {
        if (reportDiagState($other, $now, $ctx)['state'] === 'running') {
            throw new Problem('report_diag_busy');
        }
    }
    $d = reportDiagDir($dir, $token);
    if (file_exists($d) || is_link($d) || !@mkdir($d, 0700)) {
        throw new Problem('office_storage');
    }
    // Unraid takes the zip's name apart (<x>-diagnostics-<date>-<time>) and collects in /<that name> first
    $name = 'uso-diagnostics-' . date('Ymd-Hi', $now);
    writeAtomic("$d/run.json", jsonEncode(['started' => $now, 'name' => $name, 'wake' => $wake]), 0600, 0, 0);
    try {
        ($ctx['diag_launch'] ?? 'reportDiagLaunch')($bin, "$d/$name.zip", "$d/done");
    } catch (Throwable $e) {
        reportDiagDrop($dir, $token, $ctx);
        throw $e;
    }
    if (!$asleep) {
        return ['woke' => 0];
    }
    reportLogLine('Office: diagnostics for a report wake ' . count($asleep) . ' sleeping disk' . (count($asleep) === 1 ? '' : 's') . ' (the user agreed)', $ctx);
    return ['woke' => count($asleep)];
}

/**
 * Unraid's tool through atd, then — only when it made its zip — the office's own pass over it (reportDiagScrubJob(),
 * niced, in the same job); the tool's exit code lands in done (via a .tmp and mv: done is whole or absent) after both
 */
function reportDiagLaunch(string $bin, string $zip, string $done): void
{
    hostLaunch('report-diagnostics', ['/bin/sh', '-c', '"$0" "$1"; e=$?; [ "$e" = 0 ] && nice -n 10 "$3" "$4" job report-diag-scrub "$5"; echo "$e" >"$2.tmp" && mv "$2.tmp" "$2"',
        $bin, $zip, $done, PHP_BINARY, OFFICE_DIR . '/agent/agent.php', dirname($zip)]);
}

/**
 * php agent.php job report-diag-scrub <RUN_DIR/report/<token>.diag>: the office's own pass over Unraid's diagnostics,
 * right after Unraid's tool (reportDiagLaunch()), in RAM: reportDiagScrub() from <name>.zip into <name>.clean.zip,
 * the raw zip deleted whatever came of it; scrub.json says how it went (ok {hidden, seconds} | too_big | failed).
 * Only a preview's folder of exactly that shape, the user's root's own (reportRunDirReady()).
 */
function reportDiagScrubJob(string $d, array $ctx = []): int
{
    $dir = reportRunDir($ctx);
    if (!preg_match('/^[0-9a-f]{32}\.diag$/D', basename($d)) || dirname($d) !== $dir || !reportRunDirReady($dir) || is_link($d) || !is_dir($d)) {
        return 2;
    }
    $run = readJson("$d/run.json");
    if (!is_array($run) || !is_string($run['name'] ?? null) || !preg_match('/^uso-diagnostics-\d{8}-\d{4}$/D', $run['name'])) {
        return 2;
    }
    $raw = "$d/{$run['name']}.zip";
    @ini_set('memory_limit', REPORT_DIAG_MEMORY);
    $t0 = hrtime(true);
    try {
        writeAtomic("$d/scrub.started", (string) ($ctx['now'] ?? time()), 0600, 0, 0);
        $state = reportDiagScrub($raw, "$d/{$run['name']}.clean.zip", $ctx['know'] ?? reportKnow($ctx), $ctx['scrub_time'] ?? REPORT_DIAG_SCRUB_TIME);
    } catch (Throwable $e) {
        @unlink("$d/{$run['name']}.clean.zip");
        $state = ['state' => 'failed'];
        reportLogLine('Office: the diagnostics for a report could not be cleaned, they stay here (' . mb_substr($e->getMessage(), 0, 120) . ')', $ctx);
    } finally {
        @unlink($raw);
    }
    if ($state['state'] === 'ok' && function_exists('runDirReportText')) {
        // the office's own numbers of its RAM folder beside Unraid's (2026-11-20: a /run full of the office's files)
        $zip = new ZipArchive();
        if ($zip->open("$d/{$run['name']}.clean.zip") === true) {
            $zip->addFromString('unraid-secretary-office/run-dir.txt', runDirReportText($ctx['now'] ?? null));
            $zip->close();
        }
    }
    $state['seconds'] = round((hrtime(true) - $t0) / 1e9, 1);
    writeAtomic("$d/scrub.json", jsonEncode($state), 0600, 0, 0);
    return $state['state'] === 'ok' ? 0 : 1;
}

/**
 * Unraid's anonymized zip ($raw) as the office sends it ($clean): every text file through reportDiagText(), every
 * file's name through reportDiagName(), a binary file (a NUL in it: super.dat) as it is. Nothing half: any doubt
 * (not a zip, more than REPORT_DIAG_UNPACKED_MAX unpacked, longer than $budget seconds, a regex giving up) throws —
 * the diagnostics then stay here. A raw zip over REPORT_DIAG_MAX isn't looked at: too_big.
 *
 * @return array{state: string, hidden?: array<string, string>, bytes?: int}
 */
function reportDiagScrub(string $raw, string $clean, array $know, int $budget = REPORT_DIAG_SCRUB_TIME): array
{
    $t0 = hrtime(true);
    if (!class_exists('ZipArchive') || !is_file($raw) || is_link($raw)) {
        throw new RuntimeException('no zip');
    }
    $size = (int) filesize($raw);
    if ($size > REPORT_DIAG_MAX) {
        return ['state' => 'too_big', 'bytes' => $size];
    }
    if (file_exists($clean) || is_link($clean)) {
        throw new RuntimeException('clean zip already there');
    }
    $in = new ZipArchive();
    $out = new ZipArchive();
    if ($in->open($raw, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('not a zip');
    }
    if ($out->open($clean, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('cannot write the clean zip');
    }
    $seen = [];
    $names = [];
    $total = 0;
    for ($i = 0; $i < $in->numFiles; $i++) {
        $st = $in->statIndex($i);
        $name = is_array($st) && is_string($st['name'] ?? null) ? $st['name'] : null;
        if ($name === null) {
            throw new RuntimeException("entry $i unreadable");
        }
        $as = reportDiagName($name, $know, $seen);
        for ($n = 2; isset($names[$as]); $n++) {
            $as = (string) preg_replace('/(\.[A-Za-z0-9]{1,8})?$/D', "-$n\$1", reportDiagName($name, $know, $seen), 1);
        }
        $names[$as] = true;
        if (str_ends_with($name, '/')) {
            $out->addEmptyDir(rtrim($as, '/'));
            continue;
        }
        $total += (int) ($st['size'] ?? 0);
        if ($total > REPORT_DIAG_UNPACKED_MAX) {
            throw new RuntimeException('more than ' . REPORT_DIAG_UNPACKED_MAX . ' bytes unpacked');
        }
        $data = $in->getFromIndex($i);
        if (!is_string($data) || strlen($data) !== (int) ($st['size'] ?? -1)) {
            throw new RuntimeException("entry $i unreadable");
        }
        if (!str_contains($data, "\0")) {
            $data = reportDiagText($data, $know, $seen);
            if ($data === null) {
                throw new RuntimeException("a pass gave up on entry $i");
            }
        }
        if (!$out->addFromString($as, $data)) {
            throw new RuntimeException("cannot add entry $i");
        }
        unset($data);
        if ((hrtime(true) - $t0) / 1e9 > $budget) {
            throw new RuntimeException("longer than $budget s");
        }
    }
    $in->close();
    if ($names === [] || !$out->close() || !chmod($clean, 0600)) {
        throw new RuntimeException('cannot finish the clean zip');
    }
    ksort($seen, SORT_NATURAL);
    return ['state' => 'ok', 'hidden' => $seen];
}

/**
 * A text file of Unraid's diagnostics as the office sends it, whole (no line cut, the layout kept): known secrets →
 * •••, mails → ‹mail›, paths under /mnt as in the log (below a share nothing: file names), the server's domains,
 * the names (server, partners, users, shares — also as Unraid's masks —, pools and their further devices, devices),
 * public internet addresses → … (the home network's stay, as Unraid keeps them). Null when a pass gave up.
 *
 * @param array<string, string> $seen
 */
function reportDiagText(string $s, array $know, array &$seen): ?string
{
    $s = mb_scrub($s, 'UTF-8');                    // invalid bytes become «?»: the passes below read UTF-8
    foreach ($know['secrets'] as $v) {
        $s = str_replace($v, '•••', $s);
    }
    $s = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', '‹mail›', $s);
    $s = $s === null ? null : preg_replace_callback('~^.*/mnt/.*$~m', fn (array $m): string => logsNormalizePaths($m[0],
        function (string $p, string $kind) use ($know, &$seen): string {
            // the finder may take words before it along («/dev/sdd1  4T … /mnt/disks/x» in df): from /mnt/ on
            $at = $kind === 'url' ? false : strpos($p, '/mnt/');
            return $at === false || ($at > 0 && !preg_match('/\s$/', substr($p, 0, $at))) ? $p : substr($p, 0, $at) . reportPath(substr($p, $at), $kind, $know, $seen);
        }), $s);
    if ($s === null || preg_last_error() !== PREG_NO_ERROR) {
        return null;
    }
    $s = reportDomains($s, $know, $seen);
    if (preg_last_error() !== PREG_NO_ERROR) {
        return null;
    }
    $s = reportMasks(reportNames($s, $know, $seen), $know, $seen);
    if (preg_last_error() !== PREG_NO_ERROR) {
        return null;
    }
    $s = reportAddresses($s, true);
    return preg_last_error() === PREG_NO_ERROR ? $s : null;
}

/** A file's name in the zip: the office's folder in front as it is, the rest through the domains, names and masks */
function reportDiagName(string $name, array $know, array &$seen): string
{
    $name = reportNoUnicodeControls(mb_scrub($name, 'UTF-8'));
    $cut = strpos($name, '/');
    $head = $cut === false ? '' : substr($name, 0, $cut + 1);
    $rest = $cut === false ? $name : substr($name, $cut + 1);
    return $head . reportMasks(reportNames(reportDomains($rest, $know, $seen), $know, $seen), $know, $seen);
}

/** Unraid's masked share names (m---a) → the share's placeholder (reportKnow()'s masks) */
function reportMasks(string $s, array $know, array &$seen): string
{
    $masks = $know['masks'] ?? [];
    if (!$masks || !str_contains($s, '--')) {
        return $s;
    }
    $keys = array_map('strval', array_keys($masks));
    usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a));
    return (string) preg_replace_callback('/(?<![\p{L}\p{N}_\-])(?:' . implode('|', array_map(fn (string $m): string => preg_quote($m, '/'), $keys)) . ')(?![\p{L}\p{N}_\-])/u',
        function (array $m) use ($masks, $know, &$seen): string {
            $as = $masks[$m[0]];
            if (str_starts_with($as, '‹')) {
                $seen[$as] ??= array_search($as, $know['shares'] ?? [], true) ?: $m[0];
            }
            return $as;
        }, $s);
}

/**
 * Where a preview's diagnostics stand: running {since, phase: collecting | cleaning} | ready {bytes, count, files (the
 * first REPORT_DIAG_FILES names), hidden (placeholder → name: shown, never sent)} | too_big {bytes, max} | failed
 * {why: scrub — the office's own pass failed} | gone. The first look at a finished run tidies (Unraid's copy in
 * /boot/logs goes — the office made it, the user never asked for it there; Unraid's raw zip goes, only the office's
 * clean one is ever sent), checks the clean zip and keeps what was shown in list.json: the send takes exactly that
 * zip (its sha256), nothing collected later.
 */
function reportDiagState(string $d, int $now, array $ctx = []): array
{
    $run = is_link($d) ? null : readJson("$d/run.json");
    if (!is_array($run) || !is_int($run['started'] ?? null) || !is_string($run['name'] ?? null)
        || !preg_match('/^uso-diagnostics-\d{8}-\d{4}$/D', $run['name'])) {
        return ['state' => 'gone'];
    }
    $list = readJson("$d/list.json");
    if (is_array($list) && in_array($list['state'] ?? null, ['ready', 'too_big', 'failed'], true)) {
        return $list;
    }
    clearstatcache();
    if (!is_file("$d/done") || is_link("$d/done")) {
        return $now - $run['started'] > REPORT_DIAG_WAIT ? ['state' => 'failed']
            : ['state' => 'running', 'since' => $run['started'], 'phase' => is_file("$d/scrub.started") ? 'cleaning' : 'collecting'];
    }
    $exit = trim((string) @file_get_contents("$d/done", false, null, 0, 16));
    @unlink("$d/{$run['name']}.zip");                  // Unraid's own (the pass deletes it; a run cut short may not have)
    $zip = "$d/{$run['name']}.clean.zip";
    $boot = ($ctx['boot_logs'] ?? '/boot/logs') . "/{$run['name']}.zip";
    if (is_file($boot) && !is_link($boot)) {
        @unlink($boot);
    }
    $scrub = is_link("$d/scrub.json") ? null : readJson("$d/scrub.json");
    $size = is_file($zip) && !is_link($zip) ? (int) @filesize($zip) : 0;
    if ($exit !== '0') {
        $state = ['state' => 'failed'];
    } elseif (($scrub['state'] ?? null) === 'too_big') {
        $state = ['state' => 'too_big', 'bytes' => is_int($scrub['bytes'] ?? null) ? $scrub['bytes'] : 0, 'max' => REPORT_DIAG_MAX];
    } elseif (($scrub['state'] ?? null) !== 'ok' || !is_array($scrub['hidden'] ?? null) || $size <= 0) {
        $state = ['state' => 'failed', 'why' => 'scrub'];         // never Unraid's zip in its place
    } elseif ($size > REPORT_DIAG_MAX) {
        $state = ['state' => 'too_big', 'bytes' => $size, 'max' => REPORT_DIAG_MAX];
    } else {
        $state = ['state' => 'failed', 'why' => 'scrub'];
        $files = reportDiagFiles($zip);
        if ($files !== null) {
            sort($files, SORT_STRING);
            $hidden = array_filter($scrub['hidden'], fn ($v, $k) => is_string($v) && is_string($k), ARRAY_FILTER_USE_BOTH);
            $state = ['state' => 'ready', 'bytes' => $size, 'count' => count($files), 'files' => array_slice($files, 0, REPORT_DIAG_FILES),
                      'hidden' => (object) $hidden, 'sha256' => (string) hash_file('sha256', $zip)];
        }
    }
    if ($state['state'] !== 'ready') {
        @unlink($zip);
    }
    writeAtomic("$d/list.json", jsonEncode($state), 0600, 0, 0);
    return $state;
}

/** The names in a zip (ZipArchive: nothing unpacked), null when it isn't one or holds nothing */
function reportDiagFiles(string $zip): ?array
{
    if (!class_exists('ZipArchive')) {
        return null;
    }
    $z = new ZipArchive();
    if ($z->open($zip, ZipArchive::RDONLY) !== true) {
        return null;
    }
    $files = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = $z->getNameIndex($i);
        if (is_string($n) && !str_ends_with($n, '/')) {
            $files[] = reportNoUnicodeControls(mb_substr(mb_scrub($n, 'UTF-8'), 0, 200));
        }
    }
    $z->close();
    return $files ?: null;
}

/**
 * A preview's diagnostics gone: a run still collecting or being cleaned stopped (Unraid's tool and the office's pass by
 * the preview's folder — no other process names it), its folder in / (left when stopped before zipping), the copy in
 * /boot/logs, the preview's folder.
 */
function reportDiagDrop(string $dir, string $token, array $ctx = []): void
{
    $d = reportDiagDir($dir, $token);
    if (is_link($d) || !is_dir($d)) {
        return;
    }
    $run = readJson("$d/run.json");
    $name = is_array($run) && is_string($run['name'] ?? null) && preg_match('/^uso-diagnostics-\d{8}-\d{4}$/D', $run['name']) ? $run['name'] : null;
    if ($name !== null) {
        if (!is_file("$d/done")) {
            // Unraid's tool and the office's pass both name the folder
            ($ctx['diag_stop'] ?? static fn (string $folder) => run(['pkill', '-f', '--', $folder], 10))($d);
            $tmp = ($ctx['diag_root'] ?? '') . "/$name";
            if (is_dir($tmp) && !is_link($tmp)) {
                run(['rm', '-rf', '--', $tmp], 60);
            }
        }
        $boot = ($ctx['boot_logs'] ?? '/boot/logs') . "/$name.zip";
        if (is_file($boot) && !is_link($boot)) {
            @unlink($boot);
        }
    }
    foreach (scandir($d) ?: [] as $f) {
        if ($f !== '.' && $f !== '..' && !is_dir("$d/$f")) {
            @unlink("$d/$f");
        }
    }
    @rmdir($d);
}

/** office.report_diag {token, drop?}: where a preview's diagnostics stand — or, with drop: true, gone (the dialog closed) */
function reportDiagAnswer(array $r, array $ctx = []): array
{
    $token = optText($r, 'token');
    if (!preg_match('/^[0-9a-f]{32}$/D', $token)) {
        throw new Problem('bad_request');
    }
    $drop = ($r['drop'] ?? null) === null ? false : boolField($r, 'drop');
    $dir = reportRunDir($ctx);
    if ($drop) {
        reportDiagDrop($dir, $token, $ctx);
        return ['ok' => true, 'state' => 'gone'];
    }
    $state = reportDiagState(reportDiagDir($dir, $token), $ctx['now'] ?? time(), $ctx);
    unset($state['sha256']);
    return ['ok' => true] + $state;
}

/**
 * The zip to the inbox after the report: POST <inbox>/api/diag, the raw zip (application/zip) from its 0600 file in
 * RAM, the report ID and the draft's rid as headers in a 0600 curl config (never on the command line) — the Worker
 * ties it to the issue the rid became. → sent | off (the inbox doesn't take diagnostics: an older Worker, or switched
 * off) | busy (its cap for the day) | failed. A 404 is asked once more after 2 s (the inbox may not know the rid yet).
 */
function reportDiagPost(string $zip, array $kept, array $ctx = []): string
{
    $base = $ctx['url'] ?? officeFeedbackUrl();
    $dir = reportRunDir($ctx);
    if ($base === '' || !is_file($zip)) {
        return 'failed';
    }
    $file = "$dir/diag." . bin2hex(random_bytes(6)) . '.curl';
    $old = umask(0177);
    $h = @fopen($file, 'x');
    umask($old);
    $config = 'url = "' . $base . "/api/diag\"\n" . 'header = "X-Office: ' . $kept['report_id'] . "\"\n" . 'header = "X-Rid: ' . $kept['rid'] . "\"\n";
    if (!$h || @fwrite($h, $config) !== strlen($config) || !fclose($h)) {
        @unlink($file);
        return 'failed';
    }
    try {
        for ($try = 1; ; $try++) {
            [$exit, $out] = hostNet(['curl', '-s', '-S', '-m', (string) REPORT_DIAG_TIMEOUT, '--proto', str_starts_with($base, 'http://') ? '=http' : '=https',
                '--max-redirs', '0', '--max-filesize', '65536', '-H', 'Content-Type: application/zip', '-H', 'Accept: application/json',
                '-A', 'UnraidSecretaryOffice/' . AGENT_VERSION, '--data-binary', "@$zip", '-w', '\n%{http_code}', '-K', $file], REPORT_DIAG_TIMEOUT + 10);
            $why = reportDiagAnswerOf((int) $exit, (string) $out);
            if ($why !== 'again' || $try >= 2) {
                return $why === 'again' ? 'off' : $why;
            }
            ($ctx['sleep'] ?? 'sleep')(2);
        }
    } catch (Throwable) {
        return 'failed';
    } finally {
        @unlink($file);
    }
}

/** The Worker's answer to /api/diag in one word (by its `error` and `why`, never its text) */
function reportDiagAnswerOf(int $exit, string $out): string
{
    $cut = strrpos(rtrim($out), "\n");
    $code = (int) substr(rtrim($out), $cut === false ? 0 : $cut + 1);
    if ($exit !== 0 || $code === 0) {
        return 'failed';
    }
    $body = json_decode($cut === false ? '' : substr($out, 0, $cut), true, 8);
    $body = is_array($body) ? $body : [];
    if ($code >= 200 && $code < 300 && ($body['ok'] ?? null) === true) {
        return 'sent';
    }
    return match (true) {
        $code === 404 || $code === 405                                   => 'again',      // an older inbox — or the rid not known yet
        ($body['error'] ?? null) === 'refused' && ($body['why'] ?? null) === 'off' => 'off',
        ($body['error'] ?? null) === 'busy' || ($body['error'] ?? null) === 'closed' => 'busy',
        default                                                          => 'failed',
    };
}

// ===================================================================== the send

/**
 * office.report_send {token, kind, desk, title, text, name?, parts}: the kept preview — its words must be the ones the
 * page sends now (a word changed: report_stale, show it again) — minus the parts not ticked, to the makers' inbox.
 * Refused before any request: the local cap (report_day), the Worker said «closed» within a day (report_closed), the
 * preview older than REPORT_TOKEN_TTL or never made (report_stale). One token sends once: a second send gets the
 * first one's answer.
 */
function reportSend(array $r, array $ctx = []): array
{
    $now = $ctx['now'] ?? time();
    $token = optText($r, 'token');
    if (!preg_match('/^[0-9a-f]{32}$/D', $token)) {
        throw new Problem('bad_request');
    }
    $words = reportWords($r);
    $parts = reportPartsField($r);
    // the scrubber can't blank a picture: one goes only with the user's tick «I've looked at the pictures»
    $checked = $r['images_checked'] ?? false;
    if (!is_bool($checked)) {
        throw new Problem('bad_request');
    }
    if (array_intersect($parts, REPORT_IMAGE_PARTS) && !$checked) {
        throw new Problem('report_images_unchecked');
    }
    $dir = reportRunDir($ctx);
    if (!reportRunDirReady($dir)) {
        throw new Problem('office_storage');
    }
    $sent = readJson("$dir/$token.sent");
    if ($sent !== null && is_int($sent['number'] ?? null) && !is_link("$dir/$token.sent")) {
        return ['ok' => true, 'number' => $sent['number'], 'url' => reportIssueUrl($sent['url'] ?? ''), 'again' => true]
            + reportCap(reportsRead($ctx), $now);
    }
    $j = reportsRead($ctx);
    if (($j['closed_until'] ?? 0) > $now) {
        throw new Problem('report_closed');
    }
    $cap = reportCap($j, $now);
    if ($cap['left'] <= 0) {
        throw new Problem('report_day', ['n' => $cap['n'], 'next' => $cap['next']]);
    }
    // claimed by a rename: a second send of the same token at the same time finds nothing
    if (is_link("$dir/$token.json") || !@rename("$dir/$token.json", "$dir/$token.sending")) {
        throw new Problem('report_stale');
    }
    $kept = readJson("$dir/$token.sending");
    $giveBack = static fn () => @rename("$dir/$token.sending", "$dir/$token.json");
    if (!is_array($kept) || !is_int($kept['time'] ?? null) || $now - $kept['time'] > REPORT_TOKEN_TTL || $now < $kept['time'] - 60) {
        @unlink("$dir/$token.sending");
        reportImagesDrop($dir, $token);
        throw new Problem('report_stale');
    }
    if (($kept['words'] ?? null) !== $words) {
        $giveBack();
        throw new Problem('report_stale');
    }
    // the diagnostics as previewed: ready, the same zip — else the preview is shown again
    $diagZip = null;
    if (in_array(REPORT_DIAG_PART, $parts, true)) {
        $diag = isset($kept['diagnostics']) ? reportDiagState(reportDiagDir($dir, $token), $now, $ctx) : ['state' => 'gone'];
        $run = readJson(reportDiagDir($dir, $token) . '/run.json');
        // only the office's clean zip, never Unraid's own
        $diagZip = $diag['state'] === 'ready' && is_string($run['name'] ?? null) ? reportDiagDir($dir, $token) . "/{$run['name']}.clean.zip" : null;
        if ($diag['state'] === 'running') {
            $giveBack();
            throw new Problem('report_diag_running');
        }
        if ($diagZip === null || is_link($diagZip) || hash_file('sha256', $diagZip) !== ($diag['sha256'] ?? '')) {
            @unlink("$dir/$token.sending");
            reportImagesDrop($dir, $token);
            reportDiagDrop($dir, $token, $ctx);
            throw new Problem('report_stale');
        }
    }
    try {
        $body = reportBody($kept, $parts, fn (int $n): ?string => reportImageKept($dir, $token, $kept, $n));
    } catch (Problem $e) {
        @unlink("$dir/$token.sending");             // a picture isn't what was previewed (or gone): show it again
        reportImagesDrop($dir, $token);
        reportDiagDrop($dir, $token, $ctx);
        throw $e;
    }
    $pictures = count($body['images'] ?? []);
    try {
        $answer = reportPost($body, $dir, $token, $ctx);
    } catch (Throwable $e) {
        $giveBack();                    // the body couldn't be written, curl couldn't run: nothing went — the preview stays
        throw $e;
    }
    if (!$answer['ok']) {
        $giveBack();
        if ($answer['key'] === 'report_inbox') {
            reportInboxKeep('inbox', $now, $ctx);      // the dialog knows at once
        }
        if ($answer['key'] === 'report_closed') {
            $j['closed_until'] = $now + REPORT_CLOSED_FOR;
            try {
                reportsWrite($j, $ctx);
            } catch (Throwable) {
                // not remembered: the next send asks again
            }
        }
        reportLogLine("Office: a report could not be sent ({$answer['key']})", $ctx);
        throw new Problem($answer['key'], $answer['params']);
    }
    $entry = ['number' => $answer['number'], 'url' => $answer['url'], 'kind' => $words['kind'], 'title' => $words['title'],
              'desk' => $words['desk'], 'sent' => $now, 'rid' => (string) $kept['rid'], 'told' => REPORT_TOLD_NOTHING];
    try {
        writeAtomic("$dir/$token.sent", jsonEncode(['number' => $answer['number'], 'url' => $answer['url']]), 0600, 0, 0);
    } catch (Throwable) {
        // the next send of this token finds no answer — and no preview: report_stale, never a second report
    }
    @unlink("$dir/$token.sending");
    reportImagesDrop($dir, $token);
    // the report is in; now (only if ticked) the diagnostics — whatever comes of them, the zip goes here
    $diagSent = $diagZip !== null ? reportDiagPost($diagZip, $kept, $ctx) : null;
    reportDiagDrop($dir, $token, $ctx);
    $j = reportsRead($ctx);         // anew: written by nobody else, but read as late as possible
    $j['reports'][] = $entry;
    $j['closed_until'] = null;
    reportsWrite($j, $ctx);
    if (in_array(reportInboxRead($ctx)['state'] ?? null, ['inbox', 'github', 'closed'], true)) {
        reportInboxKeep('open', $now, $ctx);          // it took this one: open again
    }
    reportLogLine("Office: sent a report (#{$answer['number']}, {$words['kind']}, {$words['desk']}"
        . ($pictures ? ", $pictures picture" . ($pictures === 1 ? '' : 's') : '')
        . ($diagSent === null ? '' : ($diagSent === 'sent' ? ', diagnostics' : ", diagnostics not sent: $diagSent")) . ')', $ctx);
    return ['ok' => true, 'number' => $answer['number'], 'url' => $answer['url']] + ($diagSent === null ? [] : ['diagnostics' => $diagSent])
        + reportCap($j, $now);
}

/**
 * The request's body (the feedback concept §5.2): the kept preview with only the ticked parts —
 * {v, rid, report_id, kind, desk, title, text, name?, facts: {office, engine?, unraid, lang, browser, hired}, error?,
 * log?, images?, parts}. Without its pictures never larger than REPORT_BODY_MAX: the log's oldest lines go first.
 * $image(n): the bytes of the kept picture n as previewed (reportImageKept()), null when they aren't — report_stale.
 */
function reportBody(array $kept, array $parts, ?callable $image = null): array
{
    $w = $kept['words'];
    $p = $kept['parts'];
    $on = array_flip($parts);
    $facts = [];
    if (isset($on['versions'])) {
        $facts += $p['versions'];
    }
    if (isset($on['unraid']) && $p['unraid'] !== '') {
        $facts['unraid'] = $p['unraid'];
    }
    if (isset($on['language'])) {
        $facts += array_filter(['lang' => $p['language']['lang'], 'browser' => $p['language']['browser']], fn ($v) => $v !== '');
    }
    if (isset($on['team'])) {
        $facts['hired'] = $p['team'];
    }
    $body = ['v' => 1, 'rid' => $kept['rid'], 'report_id' => $kept['report_id'], 'kind' => $w['kind'], 'desk' => $w['desk'],
             'title' => $w['title'], 'text' => $w['text']];
    if ($w['name'] !== '') {
        $body['name'] = $w['name'];
    }
    $body['facts'] = (object) $facts;
    if (isset($on['error'], $p['error'])) {
        $e = $p['error'];
        $body['error'] = ['key' => $e['key'], 'params' => (object) $e['params']] + ($e['at'] !== null ? ['at' => gmdate('Y-m-d\TH:i:s\Z', $e['at'])] : []);
    }
    $sentParts = array_values(array_filter(REPORT_PARTS, fn ($x) => isset($on[$x]) && ($x !== 'error' || isset($p['error'])) && ($x !== 'log' || $p['log'] !== '')));
    if (in_array('log', $sentParts, true)) {
        $body['log'] = $p['log'];
    }
    $images = [];
    foreach (is_array($kept['images'] ?? null) ? $kept['images'] : [] as $i => $meta) {
        if (!isset($on[REPORT_IMAGE_PARTS[$i] ?? '']) || !is_array($meta)) {
            continue;
        }
        $data = $image !== null ? $image($i + 1) : null;
        if ($data === null) {
            throw new Problem('report_stale');
        }
        $images[] = ['type' => REPORT_IMG_MIME[$meta['type']] ?? 'image/png', 'data' => base64_encode($data)];
    }
    if ($images) {
        $sentParts[] = 'images';
    }
    $body['parts'] = $sentParts;
    while (isset($body['log']) && strlen(jsonEncode($body)) > REPORT_BODY_MAX) {
        $lines = explode("\n", $body['log']);
        array_shift($lines);
        $body['log'] = implode("\n", $lines);
    }
    if ($images) {
        $parts = $body['parts'];
        unset($body['parts']);
        $body += ['images' => $images, 'parts' => $parts];       // the Worker's field order: parts last
    }
    return $body;
}

/**
 * POST the body to <inbox>/api/report: curl through hostNet() (no shell), the body from a 0600 file in RAM (never on the
 * command line), https only — http only when the plugin's .cfg says so (FEEDBACK_URL, tests) —, 20 s, no redirects, at
 * most 64 KB back, a fixed User-Agent, nothing else of this server. The answer mapped to the office's own keys.
 *
 * @return array{ok: true, number: int, url: string}|array{ok: false, key: string, params: array}
 */
function reportPost(array $body, string $dir, string $token, array $ctx = []): array
{
    $base = $ctx['url'] ?? officeFeedbackUrl();
    if ($base === '') {
        return ['ok' => false, 'key' => 'report_offline', 'params' => []];
    }
    $file = "$dir/$token.body";
    @unlink($file);
    $old = umask(0177);
    $h = @fopen($file, 'x');
    umask($old);
    $json = jsonEncode($body);
    if (!$h || @fwrite($h, $json) !== strlen($json) || !fclose($h)) {
        @unlink($file);
        throw new Problem('office_storage');
    }
    $limit = isset($body['images']) ? REPORT_SEND_TIMEOUT_IMAGES : REPORT_SEND_TIMEOUT;     // pictures: a few MB up
    try {
        [$exit, $out, $err] = hostNet(['curl', '-s', '-S', '-m', (string) $limit, '--proto', str_starts_with($base, 'http://') ? '=http' : '=https',
            '--max-redirs', '0', '--max-filesize', '65536', '-H', 'Content-Type: application/json', '-H', 'Accept: application/json',
            '-A', 'UnraidSecretaryOffice/' . AGENT_VERSION, '--data-binary', "@$file", '-w', '\n%{http_code}', "$base/api/report"], $limit + 10);
    } finally {
        @unlink($file);
    }
    return reportAnswer($exit, $out, $ctx['now'] ?? time());
}

/**
 * The Worker's answer in the office's words — by its `error` (the Worker's SETUP.md «The contract as built»),
 * never by the HTTP status (`closed` is a 403):
 *   ok:true + number                        → sent (the url only when it is a GitHub issue's; again:true = it was one already)
 *   closed                                  → report_closed
 *   week {next, retry_after, cap?}          → report_day (the office's cap — 5 a day since 2026-11-22, 25 from 2026-10-09; the Worker keeps the
 *                                             name `week` for the offices up to 1.47; next: when a slot frees)
 *   busy {retry_after}                      → report_busy
 *   busy {why: images} key report_images_busy → report_images_busy (the inbox's bytes of pictures for the day are used up)
 *   refused {why, field?}                   → report_refused
 *   inbox {problem}                         → report_inbox (the inbox can't take issues: archived, issues off, the token
 *                                             shut out — the makers' side; a Worker up to 2026-10-21 said github)
 *   github | config | internal | anything else, an answer that isn't the Worker's → report_failed
 *   no answer at all (curl failed)          → report_offline
 * The Worker's `key` is taken when it is one of these. Never a text the Worker sends: only keys.
 *
 * @return array{ok: true, number: int, url: string}|array{ok: false, key: string, params: array}
 */
function reportAnswer(int $exit, string $out, int $now): array
{
    $cut = strrpos(rtrim($out), "\n");
    $code = (int) substr(rtrim($out), $cut === false ? 0 : $cut + 1);
    if ($exit !== 0 || $code === 0) {
        return ['ok' => false, 'key' => 'report_offline', 'params' => []];
    }
    $body = json_decode($cut === false ? '' : substr($out, 0, $cut), true, 8);
    $body = is_array($body) ? $body : [];
    if ($code >= 200 && $code < 300 && ($body['ok'] ?? null) === true && is_int($body['number'] ?? null) && $body['number'] > 0) {
        return ['ok' => true, 'number' => $body['number'], 'url' => reportIssueUrl($body['url'] ?? null)];
    }
    $keys = ['closed' => 'report_closed', 'week' => 'report_day', 'day' => 'report_day', 'busy' => 'report_busy', 'refused' => 'report_refused',
             'inbox' => 'report_inbox', 'github' => 'report_failed', 'config' => 'report_failed', 'internal' => 'report_failed'];
    $wireKeys = ['report_closed', 'report_week', 'report_day', 'report_busy', 'report_images_busy', 'report_refused', 'report_inbox', 'report_failed'];
    $key = is_string($body['key'] ?? null) && in_array($body['key'], $wireKeys, true) ? ($body['key'] === 'report_week' ? 'report_day' : $body['key'])
        : $keys[is_string($body['error'] ?? null) ? $body['error'] : ''] ?? 'report_failed';
    if ($key === 'report_busy' && ($body['why'] ?? null) === 'images') {
        $key = 'report_images_busy';
    }
    if ($key !== 'report_day') {
        return ['ok' => false, 'key' => $key, 'params' => []];
    }
    $retry = is_int($body['retry_after'] ?? null) && $body['retry_after'] > 0 ? $body['retry_after'] : null;
    $next = is_int($body['next'] ?? null) ? $body['next'] : (is_string($body['next'] ?? null) ? (strtotime($body['next']) ?: null) : null);
    $cap = is_int($body['cap'] ?? null) && $body['cap'] > 0 && $body['cap'] <= 1000 ? $body['cap'] : REPORT_CAP_DAY;
    return ['ok' => false, 'key' => 'report_day', 'params' => ['n' => $cap, 'next' => $next ?? ($retry !== null ? $now + $retry : null)]];
}

// ===================================================================== does the makers' inbox take reports?

/** RUN_DIR/report-inbox.json {v, state, checked}: the last look (RAM — a reboot asks again; not in RUN_DIR/report, which reportTidy() clears) */
function reportInboxFile(array $ctx = []): string
{
    return $ctx['inbox_file'] ?? RUN_DIR . '/report-inbox.json';
}

/** The last look, in exactly its shape — else null (never looked) */
function reportInboxRead(array $ctx = []): ?array
{
    $file = reportInboxFile($ctx);
    $j = is_link($file) ? null : readJson($file);
    return is_array($j) && in_array($j['state'] ?? null, REPORT_INBOX_STATES, true) && is_int($j['checked'] ?? null)
        ? ['state' => $j['state'], 'checked' => $j['checked']] : null;
}

function reportInboxKeep(string $state, int $now, array $ctx = []): void
{
    try {
        writeAtomic(reportInboxFile($ctx), jsonEncode(['v' => 1, 'state' => $state, 'checked' => $now]), 0600, 0, 0);
    } catch (Throwable) {
        // not kept: asked again next time
    }
}

/**
 * Whether the makers' inbox takes reports: the last look while younger than $maxAge, else one GET <inbox>/api/health
 * (reportInboxAsk()), kept. No inbox (FEEDBACK_URL / OFFICE_FEEDBACK_URL empty): null, nothing asked.
 *
 * @return array{state: string, checked: int}|null
 */
function reportInboxLook(int $maxAge, array $ctx = []): ?array
{
    $now = $ctx['now'] ?? time();
    $base = $ctx['url'] ?? officeFeedbackUrl();
    if ($base === '') {
        return null;
    }
    $kept = reportInboxRead($ctx);
    if ($kept !== null && $kept['checked'] > $now - $maxAge && $kept['checked'] <= $now + 300) {
        return $kept;
    }
    $state = reportInboxAsk($base);
    reportInboxKeep($state, $now, $ctx);
    return ['state' => $state, 'checked' => $now];
}

/**
 * GET <inbox>/api/health: curl through hostNet() (no shell), https only (http only when the plugin's .cfg says
 * FEEDBACK_URL="http://…" — tests), REPORT_INBOX_TIMEOUT, no redirects, at most 64 KB back. Nothing of this server goes
 * along — no report ID, no GUID: only the office's User-Agent.
 */
function reportInboxAsk(string $base): string
{
    try {
        [$exit, $out] = hostNet(['curl', '-s', '-S', '-m', (string) REPORT_INBOX_TIMEOUT, '--proto', str_starts_with($base, 'http://') ? '=http' : '=https',
            '--max-redirs', '0', '--max-filesize', '65536', '-H', 'Accept: application/json',
            '-A', 'UnraidSecretaryOffice/' . AGENT_VERSION, '-w', '\n%{http_code}', "$base/api/health"], REPORT_INBOX_TIMEOUT + 5);
    } catch (Throwable) {
        return 'unknown';
    }
    return reportInboxAnswer($exit, $out);
}

/**
 * The Worker's {ok, open, closed_by, problems, …} (200, or 503 with problems) in the office's words:
 *   inbox    closed_by inbox, an inbox_* problem, or a setting it can't work without — no report gets in, the makers' side
 *   github   closed by itself after GitHub's rate limit
 *   closed   closed by hand or by the burst rule (var | switch | burst)
 *   open     takes reports
 *   unknown  no answer, or none of the Worker's shape (no network, a 429, an older Worker's oddity)
 */
function reportInboxAnswer(int $exit, string $out): string
{
    $cut = strrpos(rtrim($out), "\n");
    $code = (int) substr(rtrim($out), $cut === false ? 0 : $cut + 1);
    $body = $exit === 0 && in_array($code, [200, 503], true) ? json_decode($cut === false ? '' : substr($out, 0, $cut), true, 8) : null;
    if (!is_array($body) || !is_bool($body['open'] ?? null)) {
        return 'unknown';
    }
    $problems = is_array($body['problems'] ?? null) ? array_filter($body['problems'], 'is_string') : [];
    $by = $body['closed_by'] ?? null;
    if ($by === 'inbox' || array_intersect($problems, REPORT_INBOX_NOT_READY)
        || array_filter($problems, fn (string $p): bool => str_starts_with($p, 'inbox_'))) {
        return 'inbox';
    }
    return $body['open'] ? 'open' : ($by === 'github' ? 'github' : 'closed');
}

/** A line in agent.log — never a report's words; the tests keep theirs */
function reportLogLine(string $text, array $ctx = []): void
{
    if (isset($ctx['log_lines'])) {
        $ctx['log_lines']($text);
        return;
    }
    logLine($text);
}
