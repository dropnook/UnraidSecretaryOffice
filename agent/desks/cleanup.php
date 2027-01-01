<?php
declare(strict_types=1);

/*
 * Ms. Dustdevil — knows every corner of the server and clears away what nobody uses any more.
 *
 * Her page has two parts. «Where is what» (agent/lib/where.php, up to 1.30 Ms. Whereabouts' desk):
 * shares, folders, containers, compose, VMs, disks, users and access, SMB/NFS, user scripts and cron,
 * backups, notices, plugins, «where things are» with their backup protection and her advice «If I
 * were you …» — read only, its own files (cleanup-where.json, cleanup-where-sizes.json), actions
 * where_refresh / where_scan / where_measure / where_sizes, its du jobs in her tick; its section «Storage»
 * (agent/lib/space.php: cleanup-space.json and its history, action space_refresh) with its «Map» of one share
 * (agent/lib/wheremap.php: cleanup-where-map.json, cleanup-map/<share>.json, action where_map, its job in her tick).
 *
 * «Tidying up» — what she looks at, best tidied in this order:
 *   templates  my-*.xml in dockerMan's templates-user without a container;
 *              and stray my-*.xml elsewhere on the flash or the pools, which
 *              Unraid never reads (copies, older versions, or ones to take over)
 *   stacks     Compose Manager stacks without containers, or broken ones
 *   appdata    first-level folders of the appdata share that nothing names:
 *              container mounts, templates, stacks, compose files, VMs,
 *              anything on the flash (User Scripts, plugin settings …)
 *   vms        what deleted VMs left behind: folders in the domains share,
 *              NVRAM files, TPM states and snapshot lists without their VM,
 *              and disk images in the isos share that no VM uses
 *   scripts    User Scripts that are switched off and lie around: broken
 *              (no script file), pointing to paths that are gone, or not run
 *              since the reboot and unchanged for CL_FRESH_DAYS. Scheduled or
 *              running ones are never put away; the office's own never count
 *   docker     dangling and unused images, volumes without a container,
 *              the build cache — Docker can't rename these: images and the
 *              cache are removed for good (images can be pulled again); a
 *              volume of the local driver is copied into the storeroom
 *              beside Docker's data first (cp -a, its name, driver, labels
 *              and options in the manifest) and removed only once the copy
 *              is complete; «Put back» creates it anew and copies it back.
 *              Volumes of other drivers or mounted from elsewhere (NFS,
 *              CIFS, a folder: options) can't be copied — removed for good.
 *              The build cache goes in the background (clPruneBegin())
 *   leftovers  what Mr. Restori left next to what he brought back (he never
 *              deletes either): <name>.aside-<time>, .restored-<time>,
 *              .putback-<time>, <file>.restored-aside-<time>, his folders on
 *              the flash and in libvirt.img, the safety dumps in the backup
 *              place — found from his journals, never by scanning disks.
 *              A dataset he pulled from a partner (<dataset>.restored-<time>,
 *              named by its dataset in the journal, mounted read-only under
 *              /mnt/addons) only listed: his «Remove what was pulled…» removes
 *              it, never her (why «pulled»)
 *   partners   what an ended partnership left: <pool>/UnraidSecretaryOffice-partners/<pair> datasets whose pair is
 *              gone from data/partner/pairs.json (agent/lib/partnerlook.php) — awake pools only, the size from zfs
 *              list; put away with zfs rename next to the storeroom (the run's manifest on the flash), never while
 *              the partner door receives for that pair. Also a pair's unit datasets (<pair>/<unit>) whose unit the
 *              pair's door received nothing of for 30 days (the unit stopped coming; never the door's earlier copies
 *              <unit>.old-<time> — the Team Lead's card lets those go): renamed into the partners'
 *              place on the same pool (<…-partners>/.UnraidSecretaryOffice-trash-<run>-<unit>-<pair>), never while a
 *              transfer of the door names that unit
 *   icons      containers without a picture on Unraid's Docker page and
 *              Dashboard (none set, or one Unraid can't load): she finds a
 *              logo (pictures on this server named like the app, Community
 *              Applications on this server, a table of well-known images, a
 *              checked guess — URLs of the open dashboard-icons collection,
 *              never bundled; or one the user uploads, kept in the office's
 *              folder on the flash) and sets it in the container's template
 *              or its Compose Manager override file; the old file goes into
 *              the storeroom first
 *
 * Nothing is deleted right away. What the user clears away is renamed into a
 * trash folder (CL_TRASH, "the storeroom") on the same filesystem it lives
 * on — the flash for templates and stacks, the share on its pool for appdata,
 * domains, isos and stray templates, libvirt.img for NVRAM/TPM/snapshot lists
 * — so putting away and putting back is a rename, never a copy; a rename
 * that fails is refused. A folder that is a ZFS dataset of its own is renamed
 * with zfs rename next to the storeroom (CL_TRASH-<stamp>-<name>), snapshots
 * included. Every run gets a folder <stamp>/ with a manifest.json saying where
 * each thing came from; the trash on disk is the truth, there is no index that
 * could go stale. Emptying it is the only permanent step (in the background:
 * the run is renamed to <stamp>.purging first, so it is gone at once).
 * The storeroom is a hidden folder (issue #7, CL_TRASH); one with the name it had before (CL_TRASH_OLD) is read
 * everywhere as hers and moved over once per place (clTrashMigrate()) — never written to again.
 * The old cleanup script's trash (CL_LEGACY) is shown and can be emptied, but
 * is never written to. VM definitions are never touched: a VM whose disks are
 * gone is pointed out, and removed on Unraid's VM page.
 *
 * Slow work runs in the background, polled from tick: searching the flash for
 * paths, looking for stray templates, measuring folders (file count, size on
 * disk, newest change), Docker's build cache. Sleeping disks are never touched
 * unless asked ("wake"); nothing is changed while a backup runs.
 */

const CL_TEMPLATES    = '/boot/config/plugins/dockerMan/templates-user';
const CL_COMPOSE_CFG  = '/boot/config/plugins/compose.manager/compose.manager.cfg';
const CL_COMPOSE_DEF  = '/boot/config/plugins/compose.manager/projects';
const CL_FLASH        = '/boot/config';
const CL_LIBVIRT      = '/etc/libvirt';             // libvirt.img, mounted while the VM service runs
const CL_TRASH        = OFFICE_STOREROOM;          // the storeroom: a hidden folder (issue #7)
const CL_TRASH_OLD    = OFFICE_STOREROOM_OLD;      // its name before: read for good, never written, moved over (clTrashMigrate())
const CL_LEGACY       = '_zumloeschen';            // trash of the old unraid-cleanup.sh
// folder in a trash run => kind of what is in it
const CL_KINDS        = ['templates' => 'template', 'compose' => 'stack', 'appdata' => 'appdata', 'vms' => 'domain', 'isos' => 'iso',
                         'nvram' => 'nvram', 'tpm' => 'tpm', 'snapshotdb' => 'snapshotdb', 'strays' => 'stray', 'userscripts' => 'userscript',
                         'icons' => 'icon', 'restore' => 'leftover', 'partners' => 'partner', 'packages' => 'package', 'volumes' => 'volume',
                         'shares' => 'sharecfg'];
// what something still needs can't be chosen at all (2026-10-12): a template whose container exists, an appdata folder,
// a VM's folder or disk image still in use (`force` on these kinds) — no «anyway»; the page's IN_USE_LOCKED says the same.
// Stacks in use («let go»: stopped and parked) and Mr. Restori's way back (leftovers) keep their warning and «anyway».
const CL_IN_USE_LOCKED = ['template', 'appdata', 'domain', 'iso'];
// her rooms whose datasets go into the storeroom only after the page showed what zfs rename does and the user ticked it
const CL_ZFS_CONFIRM   = ['appdata', 'domain'];
const CL_US_SCRIPTS   = US_DIR . '/scripts';
const CL_SHARE_CFGS   = '/boot/config/shares';      // every share's settings — one whose share is gone stays behind (room «flash»)
const CL_US_TMP       = '/tmp/user.scripts';         // running markers and last outputs (RAM: since the reboot)
const CL_STRAY_TTL    = 6 * 3600;                  // look for stray templates again after this (or when asked)
const CL_MEDIA        = '/\.(iso|img|qcow2|raw|vhdx?|vmdk|vdi|pat|dmg)$/i';   // what counts as a VM's disk image in the isos share
const CL_UUID         = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
const CL_BUILD_WAIT   = 30;                        // s for the build cache's question on a click (opening the page: HOUSE_DOCKER_WAIT)
const CL_PRUNE_MAX    = 6 * 3600;                  // s the clearing of the build cache may take: hundreds of layers on ZFS go one by one
const CL_PRUNE_RECORD = 'cleanup-cache-prune.json';   // in RUN_DIR while it runs: the agent may restart meanwhile
const CL_DF_WAIT      = 600;                       // s for each of «Storage»'s expensive Docker questions (dockerd counts on anyway)
const CL_DF_PARTS     = ['images', 'volumes', 'containers'];     // … one after the other, the most expensive last
const CL_DF_JOB       = 'cleanup-docker-df';
const CL_CACHE_FORMAT = 2;                         // 2: sizes are blocks on disk (1 counted apparent sizes)
const CL_FRESH_DAYS   = 30;                        // a folder changed since then is only "check"
const CL_MEASURE_TTL  = 6 * 3600;                  // a candidate's measurement must be this fresh to be put away
const CL_FLASH_TTL    = 1800;                      // search the flash again after this
const CL_PARALLEL     = 2;                         // background jobs at once (purges don't wait)
/*
 * What one background job's output the agent keeps at most (2026-11-19, a user's /run full: 1.94 wrote the flash search's
 * every /mnt mention into the RAM folder — ~1.2 × the text, 128 MB in 0.4 s —, clJobDone() then ran out of memory, the
 * agent died before removing the file, and each restart under a new pid left one more). Now the last command's output
 * comes through a pipe (clJobStart(), clJobPull()): no file anywhere; past this the job is stopped and its result partial.
 * A job may ask for less ('max'), never more.
 */
const CL_JOB_OUT_MAX  = 512 * 1024;
const CL_FLASH_FILE_MAX = 1024 * 1024;              // a file on the flash larger than this …
const CL_FLASH_BULKY    = ['*.log', '*.log.*', 'syslog*'];   // … or a log: what it names is only «mentioned» (never in use, never unused)
const CL_FLASH_PER_FILE = 200;                      // distinct places one file may name (share and first level); more = partial
const CL_ICON_BATCH     = 4;                        // pictures checked per job: at most this × CL_ICON_MAX in the private folder at once
const CL_LOCK_LOOK    = 5;                         // seconds between looks at the engine's lock from tick
const CL_FOLDER_LIMIT = 2000;
// Docker's volumes: Docker can't rename them, so what they hold is copied into the storeroom beside Docker's data first
const CL_VOLUME_NAME     = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,254}\z/D';      // Docker's own rule for a volume's name
const CL_VOLUME_LABEL    = '#^[A-Za-z0-9][A-Za-z0-9._/:-]{0,254}\z#D';    // a label's key as she puts it back (no «=»: --label k=v)
const CL_VOLUME_LABELS   = 200;
const CL_VOLUME_COPY_MAX = 4 * 3600;        // one volume's copy (into the storeroom or back) may take this long
const CL_VOLUME_PULSE    = 15;              // seconds between the agent's pulses while a copy runs (its heartbeat goes stale after 70)
// Mr. Restori's leftovers: his journals (DATA_DIR/restore/<id>/journal.json, root only) say what he put aside
const CL_RESTORE_ID     = '/^(\d{8}-\d{6})-[0-9a-f]{4}$/D';      // a restore: <time>-<random>; the time is in all he leaves
const CL_RESTORE_MAX    = 200;                                   // journals read, newest first
const CL_RESTORE_ASIDE  = OFFICE_ASIDE;                         // his folder on the flash and in libvirt.img (hidden, issue #7)
const CL_RESTORE_ASIDE_OLD = OFFICE_ASIDE_OLD;                   // its name before: read for good, moved over by clTrashMigrate()
const CL_LEFTOVER_NAME  = '/\.(aside|restored|putback|restored-aside)-(\d{8}-\d{6})$/D';
const CL_SAFETY_DUMPS   = '#^/mnt/[^/]+/[^/]+/(?:backup|unraid-backup)/restore/[^/\x00-\x1f]+/(\d{8}-\d{6})$#D';   // <backup place>/restore/<app>/<time>
const CL_TEXT_MAX     = 256 * 1024;
const CL_COMPOSE_FILES  = ['compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'];
const CL_OVERRIDE_FILES = ['compose.override.yaml', 'compose.override.yml', 'docker-compose.override.yaml', 'docker-compose.override.yml'];
// pictures: where Unraid's Docker page looks for them and keeps them (DockerClient.php, $dockerManPaths)
const CL_TEMPLATES_USB  = '/boot/config/plugins/dockerMan/templates';        // Unraid reads these too, after templates-user
const CL_DOCROOT        = '/usr/local/emhttp';
const CL_DM_JSON        = CL_DOCROOT . '/state/plugins/dynamix.docker.manager/docker.json';   // per container the picture it shows
const CL_DM_RAM         = CL_DOCROOT . '/state/plugins/dynamix.docker.manager/images';        // <name>-icon.png, in RAM
const CL_DM_DISK        = '/var/lib/docker/unraid/images';                                    // the copies that last
const CL_DM_WEB         = '/state/plugins/dynamix.docker.manager/images';
const CL_DM_FALLBACK    = CL_DOCROOT . '/plugins/dynamix.docker.manager/images/question.png';
const CL_DM_FALLBACK_WEB = '/plugins/dynamix.docker.manager/images/question.png';
const CL_LOOP_VERSIONS  = ['7.3.2'];         // their Docker page and Dashboard reload a missing question.png forever
const CL_STANDINS       = [CL_DOCROOT . '/plugins/compose.manager/images/question.png', CL_DOCROOT . '/plugins/dynamix/images/default.png'];
const CL_CA_TEMPLATES   = '/tmp/community.applications/tempFiles/templates_new.json';         // Community Applications' feed (RAM)
const CL_CA_PATTERN     = 's:4:"Name";|s:10:"Repository";s:[0-9]+:"[^"]*"|s:4:"Icon";s:[0-9]+:"[^"]*"|"(Name|Repository|Icon)": *"[^"]*"';
const CL_ICON_CDN       = 'https://cdn.jsdelivr.net/gh/homarr-labs/dashboard-icons/png/';    // github.com/homarr-labs/dashboard-icons
const CL_ICON_LABEL     = 'net.unraid.docker.icon';
const CL_ICON_MAX       = 1 << 20;
const CL_ICON_OK_TTL    = 7 * 86400;         // a picture that loaded is checked again after this
const CL_ICON_BAD_TTL   = 86400;             // one that didn't, after this (or at a tour)
const CL_DM_IMAGES      = '/boot/config/plugins/dockerMan/images';      // where Unraid's own templates keep local pictures
const CL_ICON_DIR       = '/boot/config/plugins/' . OFFICE_PLUGIN . '/icons';   // pictures the user uploaded (the office's own)
const CL_SQUARE_SIDE    = 256;              // a picture from the web that isn't square is kept as a square copy of at most this
const CL_UPLOAD_MAX     = 512 * 1024;        // an uploaded picture: a PNG of at most this …
const CL_UPLOAD_SIDE    = 512;               // … and at most this wide and high (the page makes 256)
const CL_PREVIEW_BUDGET = 1536 * 1024;       // previews of pictures on this server in the room's state, all together
// Apple's Time Machine: no open collection has it. Unraid's templates keep it in dockerMan/images; a hosted copy
// that loads without a User-Agent (checked like every other address before it is offered)
const CL_ICON_TIMEMACHINE      = '/time[-_]?machine/i';
const CL_ICON_TIMEMACHINE_FILE = CL_DM_IMAGES . '/AppleTimeMachine.png';
const CL_ICON_TIMEMACHINE_URLS = [];   // no stable hosted copy of Apple's logo is known (Wikimedia refuses Unraid's downloader); the local file comes first
// well-known images (their name without registry and tag) => the collection's name for the logo;
// databases and caches first, so the one in an app's stack gets the database's logo, not the app's
const CL_ICON_TABLE = [
    '#(^|/)[\w.-]*(postgres|pgvecto|vectorchord|vchord|postgis|timescaledb)[\w.-]*$#' => 'postgres',
    '#(^|/)mariadb[\w.-]*$#'                       => 'mariadb',
    '#(^|/)(mysql|percona)[\w.-]*$#'               => 'mysql',
    '#(^|/)mongo(db)?[\w.-]*$#'                    => 'mongodb',
    '#(^|/)valkey[\w.-]*$#'                        => 'valkey',
    '#(^|/)(redis|keydb)[\w.-]*$#'                 => 'redis',
    '#(^|/)immich#'                                => 'immich',
    '#(^|/)nextcloud#'                             => 'nextcloud',
    '#(^|/)jellyfin$#'                             => 'jellyfin',
    '#^plexinc/|(^|/)(plex|pms-docker)$#'          => 'plex',
    '#^emby/|(^|/)(emby|embyserver[\w-]*|arch-emby)$#' => 'emby',
    '#(^|/)(httpd|apache2?)$#'                     => 'apache',
    '#(^|/)php$#'                                  => 'php',
    '#nginx-proxy-manager#'                        => 'nginx-proxy-manager',
    '#(^|/)nginx(-unprivileged)?$#'                => 'nginx',
    '#(^|/)home-?assistant$#'                      => 'home-assistant',
    '#(^|/)adguard-?home$#'                        => 'adguard-home',
    '#(^|/)pi-?hole$#'                             => 'pi-hole',
    '#(^|/)(eclipse-)?mosquitto$#'                 => 'mosquitto',
    '#(^|/)node-?red$#'                            => 'node-red',
    '#^onlyoffice/#'                               => 'onlyoffice',
    '#^vaultwarden/|(^|/)vaultwarden$#'            => 'vaultwarden',
    '#^goauthentik/#'                              => 'authentik',
    '#(^|/)portainer(-ce|-ee)?$#'                  => 'portainer',
    '#(^|/)rustdesk[\w-]*$#'                       => 'rustdesk',
    '#(^|/)wg-easy$#'                              => 'wireguard',
    '#(^|/)open-?webui$#'                          => 'open-webui',
    '#(^|/)paperless-?ngx$#'                       => 'paperless-ngx',
    '#(^|/)uptime-?kuma$#'                         => 'uptime-kuma',
    '#(^|/)(code-server|openvscode-server)$#'      => 'code-server',
    '#(^|/)qbittorrent[\w-]*$#'                    => 'qbittorrent',
    '#(^|/)bitcoin(d|-core)?$#'                    => 'bitcoin',
    '#(^|/)cloudflare[\w-]*$#'                     => 'cloudflare',
    '#(^|/)time-?machine$#'                        => 'apple',
    '#(^|/)virtual-dsm$#'                          => 'synology',
];
// words that say nothing about an app: never a guess of their own
const CL_ICON_GENERIC = ['docker', 'server', 'app', 'web', 'base', 'alpine', 'latest', 'image', 'service', 'open', 'unraid', 'arch', 'custom', 'test'];
// a stack's service that is its database or cache: its picture doesn't become the stack's
const CL_ICON_HELPERS = '/(^|[-_])(db|database|postgres|postgresql|pg|mariadb|mysql|mongo|mongodb|redis|valkey|cache|cron|worker)([-_]|$)/i';
const CL_ICON_DB_LOGOS = ['postgres', 'mariadb', 'mysql', 'mongodb', 'valkey', 'redis'];
// the stack's main app (Compose Manager's icon_url shows its picture): rather a "server", "app" or "web" — a side
// part like machine learning only when nothing better is there
const CL_ICON_MAIN    = '/(^|[-_.])(server|app|web)([-_.]|$)/i';
const CL_ICON_SIDE    = '/(^|[-_.])(machine[-_.]?learning|ml|worker)([-_.]|$)/i';

// mentions on the flash that don't make a folder "used": caches, shell history, plugin installers
const CL_WEAK = '#^(history/|plugins-removed/|[^/]+\.plg$|plugins/[^/]+\.plg$|plugins/dockerMan/(buildx|templates|template-repos|images)/'
              . '|plugins/dynamix\.my\.servers/configs/docker\.organizer\.json$|plugins/compose\.manager/containers\.cache\.json$)#';

require_once __DIR__ . '/../lib/partnerlook.php';
require_once __DIR__ . '/../lib/where.php';
require_once __DIR__ . '/../lib/space.php';
require_once __DIR__ . '/../lib/wheremap.php';

const CL_WHERE_DEBOUNCE = 60;      // «where_refresh»: a look younger than this is fresh enough (several tabs ask at once)
// her tour on schedule (2026-10-29): the plugin's cron file calls `job.sh cleanup` → `php agent.php job cleanup-tour-due`,
// which leaves this mark in RAM; her tick takes it and tours as a click on «Tour» would — never with «wake»
const CL_TOUR_DUE     = 'cleanup-tour.due';
const CL_TOUR_DUE_MAX = 6 * 3600;   // a mark older than this (the agent away all that time) goes unread: the next one comes
// her purges as the Night Watchman reads them (2026-12-20): what she empties herself is no loss — a purge between two of
// his rounds leaves no rm in /proc for him to see (2026-12-19: «202 313 files gone from appdata»). RAM, root only: the
// path being emptied, when it began and ended, the rm's pid, how many names it removed so far (rm -v counted by awk: files
// and folders, as ZFS's nunlinks and XFS's own counter count them) and the bytes her measurement found in it (null: not
// measured); at most CL_PURGE_NOTES; a line not written for CL_PURGE_KEEP (ended, or cut off by an agent restart) goes
const CL_PURGE_RECORD = 'cleanup-purges.json';
const CL_PURGE_NOTES  = 32;
const CL_PURGE_KEEP   = 86400;
const CL_PURGE_EVERY  = 10;          // seconds between notes of a purge's count while it runs
// rm -v prints a line per name it removed: counted, a line every 2000 and the sum at the end (a few bytes, never its names)
const CL_PURGE_COUNT  = '{n++} n%2000==0{print n; fflush()} END{print n+0}';

$GLOBALS['clState'] = null;
$GLOBALS['clCtx'] = ['roots' => [], 'asleep' => []];
$GLOBALS['clJobs'] = ['queue' => [], 'running' => []];
$GLOBALS['clPurgeTries'] = [];

desk('cleanup', [
    // she knows where everything is on every server; without Docker and VMs there's just nothing to sweep up
    'fit'     => fn (): array => (readCfg('/boot/config/docker.cfg')['DOCKER_ENABLED'] ?? 'no') === 'yes'
                                 || (readCfg('/boot/config/domain.cfg')['SERVICE'] ?? 'disable') === 'enable'
                                 ? fit(true, 'yes') : fit(true, 'where'),
    'start'   => function (): void {
        try {
            whereStart();
        } catch (Throwable $e) {
            logLine('cleanup: «where is what» failed at the start: ' . $e->getMessage());
        }
        spaceStart();
        clDockerJobsStart();
        whereMapStart();
        clScan();
    },
    'tick'    => fn () => clTickEach(clTickParts()),
    'jobs'    => ['cleanup-tour-due' => fn (array $args) => clTourDue(), WHERE_MAP_JOB => fn (array $args) => whereMapJob($args), SPACE_JOB => fn (array $args) => spaceLookJob(),
                  CL_DF_JOB => fn (array $args) => clDfJob($args),
                  // her let-go: her storerooms deleted (agent/lib/leftovers.php, officeStoreroomsLetGo())
                  'letgo-storerooms' => fn (array $args) => officeLetGoStoreroomsJob()],
    'checks'  => fn (): array => clChecks(),
    'metrics' => fn (): array => clMetrics(),
    'actions' => [
        'refresh' => fn (array $r) => ['ok' => true, 'state' => clScan(ask: 'page')],
        'scan'    => fn (array $r) => ['ok' => true, 'state' => clScan(optBool($r, 'wake'), true, true, 'click')],
        // «Ask again» after Docker didn't answer about its build cache
        'cache_ask' => fn (array $r) => ['ok' => true, 'state' => clScan(ask: 'click')],
        'schedule' => fn (array $r) => clSetSchedule(cronField($r)),
        'install' => fn (array $r) => clInstall(textField($r, 'id')),
        'measure' => fn (array $r) => clMeasure(idList($r, 'ids')),
        'detail'  => fn (array $r) => clDetail(textField($r, 'id')),
        'park'    => fn (array $r) => clPark(idList($r, 'ids'), optBool($r, 'force'), optBool($r, 'zfs_ok')),
        'zfs_preview' => fn (array $r) => clZfsPreview(idList($r, 'ids')),
        'restore' => fn (array $r) => clRestore(idList($r, 'ids')),
        'purge'   => fn (array $r) => clPurge(idList($r, 'ids'), optBool($r, 'volumes'), optBool($r, 'images')),
        'remove'  => fn (array $r) => clRemove(idList($r, 'ids')),
        'icons'   => fn (array $r) => clIconsApply(clIconItems($r)),
        'icon_fallback' => fn (array $r) => clIconFallback(),
        // «Where is what»: her look at the whole server (agent/lib/where.php)
        'where_refresh' => fn (array $r) => ['ok' => true, 'state' => whereFresh(CL_WHERE_DEBOUNCE)],
        'where_scan'    => fn (array $r) => ['ok' => true, 'state' => whereTour($wake = optBool($r, 'wake')), 'space' => spaceScan($wake)],
        'where_measure' => fn (array $r) => whereMeasure(idList($r, 'paths')),
        'where_sizes'   => fn (array $r) => ['ok' => true, 'sizes' => whereSizes()],
        // «Storage» on «Where is what»: how full every pool, disk and share is (agent/lib/space.php), read only
        'space_refresh' => fn (array $r) => ['ok' => true, 'state' => spaceFresh(CL_WHERE_DEBOUNCE)],
        // … what Docker's images, volumes and containers take: expensive, so only on this click, in the background
        'docker_df'     => fn (array $r) => clDfAsk(),
        // its «Map»: one share down to the files, a scan on the user's click (agent/lib/wheremap.php), read only
        'where_map'     => fn (array $r) => whereMapAsk(idList($r, 'paths')),
        // «leave these places out» (agent/lib/skipplaces.php): the user's list, then every look of hers anew with it
        'skip_set'      => fn (array $r) => clSkipSet(officeSkipRequest($r)),
    ],
    // let go (agent/lib/letgo.php): her looks and their caches, the maps, the Storage history, her schedule's record (her
    // folder and every cleanup-* entry in the data folder: LETGO_DATA) and the places left out — not while a look of hers
    // measures or scans. Her storerooms go too, for good, with everything in
    // them (1.99.7, the owner's rule 7: agent/lib/leftovers.php, the remove's code, in the background) — once, by the note
    // of her let-go here, never because she isn't hired (letGoStoreroomsDue()). The pictures she hung stay (containers point at them)
    'letgo'   => [
        'busy'  => fn (): ?string => clLetGoBusy(),
        'clear' => function (): array {
            $GLOBALS['clJobs']['queue'] = $GLOBALS['waJobs']['queue'] = $GLOBALS['whereMapJobs']['queue'] = [];
            return officeStoreroomsLetGo();
        },
        'files' => fn (): array => clLetGoFiles(),
    ],
]);

/**
 * The parts of her tick (every ~150 ms, each cheap): her own jobs, the backup flag, the du jobs of «where is
 * what» asked for on her page, the history of «Storage» (a look every SPACE_EVERY s) — each on its own (clTickEach), so one that throws doesn't stop the others
 *
 * @return array<string, callable(): void>
 */
/**
 * The user's list of places to leave out saved (officeSkipSave(): what a newer office wrote kept), then «Where is what»,
 * «Storage» and her rooms looked at anew with it — without waking anything; what she queued before for a place now left
 * out is dropped when its turn comes (whereJobsTick(), whereMapTick(), clMeasureQueue()).
 */
function clSkipSet(array $list): array
{
    $saved = officeSkipSave($list);
    logLine(sprintf('Dustdevil leaves out: %s', officeSkipEmpty($saved) ? 'nothing'
        : implode(', ', array_merge($saved['array'] ? ['the array'] : [], array_map(fn ($p) => "pool $p", $saved['pools']),
                                    array_map(fn ($s) => "share $s", $saved['shares'])))));
    $where = whereScan();
    return ['ok' => true, 'skip' => $where['skip'], 'where' => $where, 'space' => spaceScan(), 'state' => clScan()];
}

/** Her let-go waits while a look of hers measures, scans or reads the Storage (agent/lib/letgo.php) */
/** What her let-go clears of her own (agent/lib/letgo.php): her looks, caches, maps, history, schedule's record, places left out */
function clLetGoFiles(): array
{
    return [clCacheFile(), clScheduleFile(), DATA_DIR . '/' . WHERE_FILE, DATA_DIR . '/' . WHERE_SIZES_FILE, DATA_DIR . '/' . WHERE_MAP_FILE,
            DATA_DIR . '/' . WHERE_MAP_DIR, spaceFile(), spaceHistoryFile(), officeSkipFile(), RUN_DIR . '/' . CL_TOUR_DUE, RUN_DIR . '/' . CL_PURGE_RECORD, RUN_DIR . '/' . CL_PRUNE_RECORD];
}

function clLetGoBusy(): ?string
{
    foreach (['clJobs', 'waJobs', 'whereMapJobs'] as $k) {
        $jobs = $GLOBALS[$k] ?? null;
        if (is_array($jobs) && !empty($jobs['running'])) {
            return 'cleanup_looking';
        }
    }
    return ($GLOBALS['spaceLook'] ?? null) !== null ? 'cleanup_looking' : null;
}

function clTickParts(): array
{
    return ['jobs' => 'clJobsTick', 'prune' => 'clPruneTick', 'backup' => 'clBackupFlagTick', 'where' => 'whereJobsTick', 'drill' => 'clDrillCopiesTick',
            'docker' => 'clDockerBackTick', 'scheduled' => 'clScheduledTick', 'space' => 'spaceTick', 'map' => 'whereMapTick'];
}

/** Her schedule's record (DATA_DIR/cleanup/schedule.json, tests: `$GLOBALS['clScheduleFile']`): {v, last: {at, how, asleep}} */
function clScheduleFile(): string
{
    return $GLOBALS['clScheduleFile'] ?? DATA_DIR . '/cleanup/schedule.json';
}

/** php agent.php job cleanup-tour-due — her line in the plugin's cron file: a mark in RAM for her tick (nothing else here) */
function clTourDue(): int
{
    @mkdir(RUN_DIR, 0700, true);
    writeAtomic(RUN_DIR . '/' . CL_TOUR_DUE, (string) time(), 0600, 0, 0);
    return 0;
}

/**
 * Every tick: her tour on schedule, when the cron line left its mark — one stat in RAM otherwise. The tour is the one a
 * click on «Tour» makes — «Where is what» (whereTour) and her rooms (clScan), both without wake: what sleeps is left out
 * and named, as on her page; the time and what slept go into her schedule's record. Not hired, or a mark from long ago:
 * taken away, no tour. $scan, $hired: the tests' stand-ins (her look given, whether she works here).
 */
function clScheduledTick(?callable $scan = null, ?bool $hired = null): void
{
    $mark = RUN_DIR . '/' . CL_TOUR_DUE;
    if (!is_file($mark)) {
        return;
    }
    $at = (int) trim((string) @file_get_contents($mark));
    @unlink($mark);
    if (!($hired ?? in_array('cleanup', staffHired(), true))) {
        return;
    }
    if ($at <= 0 || time() - $at > CL_TOUR_DUE_MAX) {
        logLine('Dustdevil: her tour on schedule from ' . ($at > 0 ? date('Y-m-d H:i', $at) : '?') . ' came too late - skipped, the next one comes');
        return;
    }
    $how = 'ok';
    $state = [];
    try {
        // as «Tour» on her page: «Where is what» first, then her rooms — both without wake
        if ($scan === null) {
            whereTour(false);
        }
        $state = ($scan ?? fn () => clScan(false, true, true))();
    } catch (Throwable $e) {
        $how = 'failed';
        logLine('Dustdevil: her tour on schedule failed - ' . $e->getMessage());
    }
    $asleep = clTourAsleep($state);
    clScheduleRecord(['at' => time(), 'how' => $how, 'asleep' => $asleep]);
    logLine('Dustdevil: her tour on schedule' . ($how === 'ok' ? ' done' : ' failed') . ($asleep ? ' - asleep, left out: ' . implode(', ', $asleep) : ''));
    if ($how === 'ok' && $state && $scan === null) {
        clWrite(clBuild());            // the record in her state at once (the page shows it with the tour's result)
    }
}

/** What her tour left out because it slept (the places' and rooms' `asleep` of her state): the disks and pools, once each */
function clTourAsleep(array $state): array
{
    $names = [];
    foreach ([$state['appdata']['asleep'] ?? [], $state['vms']['domains']['asleep'] ?? [], $state['vms']['isos']['asleep'] ?? [],
              $state['leftovers']['asleep'] ?? [], $state['partners']['asleep'] ?? [], $state['trash']['asleep'] ?? []] as $list) {
        foreach ((array) $list as $n) {
            if (is_string($n) && $n !== '') {
                $names[$n] = true;
            }
        }
    }
    $names = array_keys($names);
    sort($names, SORT_NATURAL);
    return $names;
}

/** Writes her schedule's record: the last tour on schedule (unknown keys kept) */
function clScheduleRecord(array $last): void
{
    $file = clScheduleFile();
    $rec = readJson($file) ?? [];
    $rec = ['v' => 1, 'last' => $last] + $rec;
    try {
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0700, true);
        }
        writeAtomic($file, jsonEncode($rec), 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Dustdevil: ' . $e->getMessage());
    }
    unset($GLOBALS['clSched']);
}

/**
 * Her schedule for the page: her line in the plugin's cron file (officeJobSchedule('cleanup'), read at most once a
 * minute — the state is built after every measurement) and her last tour on schedule. $cron: the tests' cron file.
 */
function clSchedule(?string $cron = null): array
{
    $c = $GLOBALS['clSched'] ?? null;
    if ($cron === null && is_array($c) && time() - $c['t'] < 60) {
        return $c['v'];
    }
    $last = readJson(clScheduleFile())['last'] ?? null;
    $ok = is_array($last) && is_int($last['at'] ?? null) && in_array($last['how'] ?? null, ['ok', 'failed'], true);
    $v = officeJobSchedule('cleanup', $cron ?? OFFICE_CRON)
        + ['last' => $ok ? ['at' => $last['at'], 'how' => $last['how'], 'asleep' => array_values(array_filter((array) ($last['asleep'] ?? []), 'is_string'))] : null];
    if ($cron === null) {
        $GLOBALS['clSched'] = ['t' => time(), 'v' => $v];
    }
    return $v;
}

/** Her tour on schedule set (cron) or off (null): her line in the plugin's cron file; the answer brings her state */
function clSetSchedule(?string $cron, ?string $file = null, bool $apply = true): array
{
    $live = officeJobSetSchedule('cleanup', $cron, $file ?? OFFICE_CRON, $apply);
    unset($GLOBALS['clSched']);
    logLine('Dustdevil: her tour on schedule ' . ($cron !== null ? "set to $cron" : 'switched off') . ($live ? '' : ' (not in the crontab yet)'));
    $state = clBuild();
    if ($state) {
        clWrite($state);
    }
    return ['ok' => true, 'live' => $live, 'state' => $state ?: clScan()];
}

/**
 * Docker answers again after a look of hers found it silent (B15): the page shows her saved looks, and the web side asks
 * again only once they are older than refresh_after (5 min, «where is what» 10) — after the fix her page went on saying
 * «Docker isn't answering» that long (parking lot 10-22). Each tick: two flags read; only when one of her looks said silent
 * the house is asked (houseDockerBackLook(): never inside the quiet time, one short look at most once per quiet time) and,
 * Docker answering, the look that said so is taken anew — her tidying and «where is what». $scan, $where, $back: the tests' stand-ins.
 */
function clDockerBackTick(?callable $scan = null, ?callable $where = null, ?callable $back = null): void
{
    $mine = !empty($GLOBALS['clState']['docker']['silent']);
    $there = !empty($GLOBALS['where']['system']['docker']['silent']);
    if ((!$mine && !$there) || !($back ?? 'houseDockerBackLook')()) {
        return;
    }
    logLine('Dustdevil: Docker answers again - ' . ($mine && $there ? 'both her looks' : ($mine ? 'her look' : '«where is what»')) . ' taken anew');
    if ($there) {
        ($where ?? 'whereScan')();
    }
    if ($mine) {
        ($scan ?? 'clScan')();
    }
}

/**
 * Runs every part; one that throws is said once in the log (every tick would fill it) and again only after
 * it worked once more — the others go on. The agent's loop does the same for every desk's tick.
 *
 * @param array<string, callable(): void> $parts
 */
function clTickEach(array $parts): void
{
    $failed = &$GLOBALS['clTickFailed'];
    $failed ??= [];
    foreach ($parts as $name => $part) {
        try {
            $part();
            if (isset($failed[$name])) {
                unset($failed[$name]);
                logLine("cleanup: tick $name works again");
            }
        } catch (Throwable $e) {
            if (!isset($failed[$name])) {
                $failed[$name] = true;
                logLine("cleanup: tick $name failed: " . $e->getMessage());
            }
        }
    }
}

/** Her numbers for Prometheus (lib/metrics.php, once a minute): what lies in her storeroom, as of her last look */
function clMetrics(): array
{
    $trash = metricsCached(deskFile('cleanup'), fn (string $f) => readJson($f)['trash'] ?? null);
    return is_array($trash) ? [
        metricsGauge('uso_cleanup_storeroom_bytes', 'What lies in Ms. Dustdevil\'s storeroom, put away and not yet emptied', (int) ($trash['bytes'] ?? 0)),
        metricsGauge('uso_cleanup_storeroom_runs', 'How many times things were put into her storeroom and are still there', count((array) ($trash['runs'] ?? []))),
    ] : [];
}

// ===================================================================== tour

/**
 * Reads the server (quick part), queues the slow work, builds the state.
 * $jobs = false: only look (before changing something — no new search may
 * hold up the change that is about to happen).
 * $ask: who wants Docker asked about its build cache — «page» (someone opened or renewed her page), «click» (asked for,
 * or something was just removed) or nobody: the agent's start, a tick and her schedule never ask (clBuildAsk()).
 */
function clScan(bool $wake = false, bool $jobs = true, bool $deep = false, string $ask = ''): array
{
    if (isset($GLOBALS['clScanStub'])) {
        return ($GLOBALS['clScanStub'])();        // tests: her look given (an action on a fixture, never the server's)
    }
    $t0 = microtime(true);
    $GLOBALS['clFresh'] = [];                    // share settings, ZFS mountpoints: read anew on every tour (the agent runs for weeks)
    $roots = clRoots();
    $asleep = sleepingDisks();
    $domain = readCfg('/boot/config/domain.cfg');
    $settings = [
        'appdata' => readCfg('/boot/config/docker.cfg')['DOCKER_APP_CONFIG_PATH'] ?? '/mnt/user/appdata/',
        'domains' => $domain['DOMAINDIR'] ?? '/mnt/user/domains/',
        'isos'    => $domain['MEDIADIR'] ?? '/mnt/user/isos/',
    ];
    $places = array_map(fn ($path) => clSharePlaces($path, $roots, $asleep), $settings);
    $GLOBALS['clCtx'] = ['roots' => $roots, 'asleep' => $asleep];
    $vms = clVmFacts();
    // issue #7: the folders of the old names moved over once — the flash's and libvirt.img's first (his journals name
    // what lies there), the storerooms in the shares below, once their places are known
    clTrashMigrate(array_merge([CL_FLASH . '/' . CL_TRASH], $vms['ok'] ? [CL_LIBVIRT . '/' . CL_TRASH] : [], clAsideRoots($vms['ok'])));
    $leftovers = clLeftovers($vms['ok']);       // Mr. Restori's, from his journals
    $stores = clStoreroomLook(clCache()['storerooms'] ?? []);       // her share storerooms on sleeping pools and disks (C-M9)
    $sleeping = array_values(array_filter(array_unique(array_merge(array_merge(...array_column($places, 'asleep')), $leftovers['asleep'], $stores['asleep'])),
        fn ($r) => !officeRootSkipped((string) $r)));         // a left-out place is never woken for her (skipplaces.php)
    if ($wake && $sleeping) {
        $woken = clWake($sleeping);
        $asleep = sleepingDisks();
        foreach ($woken as $name) {
            $asleep[$name] = false;            // Unraid's bookkeeping lags behind
        }
        $places = array_map(fn ($path) => clSharePlaces($path, $roots, $asleep), $settings);
        $GLOBALS['clCtx'] = ['roots' => $roots, 'asleep' => $asleep];
        $leftovers = clLeftovers($vms['ok']);
        $stores = clStoreroomLook(clCache()['storerooms'] ?? []);
    }

    $docker = clDocker();
    $place = $docker['ok'] ? clVolumePlace() : null;
    $GLOBALS['clCtx']['volumes'] = $place && !$place['asleep'] ? $place['root'] : null;      // her storeroom for Docker's volumes
    $cache = clCache();
    $partners = clPartners();                    // what ended partnerships left (awake pools only)
    // the storerooms Mr. Backupsy's let-go put his packages into (agent/desks/backup-letgo.php): also on array disks; and those
    // Mr. Restori's drill put a share's scratch folder into (drillTrashRoots(), 2026-10-17)
    $extraTrash = array_merge($leftovers['trash'], backupLetGoTrashRoots($asleep), function_exists('drillTrashRoots') ? drillTrashRoots($asleep) : []);
    clTrashMigrate(array_keys(clTrashRoots($places, $vms, $extraTrash)));
    $raw = [
        'docker'    => $docker,
        'templates' => clTemplates($docker),
        'stacks'    => clStacks($docker, $cache),
        'strays'    => clStrays($cache, $docker),
        'appdata'   => $places['appdata'] + ['folders' => clWithoutLeftovers(clShareFolders($places['appdata']), $leftovers['list'], $places['appdata']['share'])],
        'domains'   => $places['domains'] + ['folders' => $vms['enabled'] ? clWithoutLeftovers(clShareFolders($places['domains']), $leftovers['list'], $places['domains']['share'])
                                                                         : ['list' => [], 'files' => 0]],
        'isos'      => $places['isos'] + ['files' => $vms['enabled'] ? clWithoutLeftovers(['list' => clMediaFiles($places['isos'])], $leftovers['list'], $places['isos']['share'])['list'] : []],
        'compose'   => clForeignCompose($docker),
        'scripts'   => clUserScripts(),
        'flash'     => clShareCfgs(),                     // share settings whose share is gone (helmi1987, 2026-10-12)
        'vms'       => $vms,
        'libvirt'   => clLibvirtOrphans($vms),
        'leftovers' => $leftovers,
        'partners'  => $partners,
        'snaponly'  => clSnapOnlyShares(),               // empty shares whose snapshots still hold space (a hint, 2026-10-17)
        'drill'     => clDrillLeftovers($deep),           // what crashed drills of Mr. Restori's left (his sweeper's own look: quick, deep when asked/hourly)
        'trash'     => clTrashRuns($places, $vms, $extraTrash, $partners['there'], $partners['asleep']),
        'trash_asleep' => $stores['asleep'],
    ];
    $raw['icons'] = clIcons($docker, $raw['stacks']);
    $raw['zfs_space'] = clZfsSpace(clRawDatasets($raw));
    $raw['at'] = time();                                     // when she last looked (a clBuild() after a measurement is no new look)     // what a dataset holds with its snapshots (find sees only the live files)
    $cache['storerooms'] = $stores['seen'];
    clSaveCache($cache);
    $GLOBALS['clRaw'] = $raw;

    $hired = $jobs && in_array('cleanup', staffHired(), true);
    if ($hired && $raw['icons']) {
        clIconQueue($raw['icons'], $deep);
    }
    if ($hired && time() - (int) ($cache['flash']['at'] ?? 0) > CL_FLASH_TTL) {
        clJobAdd('flash', 'flash', clFlashSearch(CL_FLASH), 300, true);
    }
    if ($hired && ($deep || time() - (int) ($cache['strays']['at'] ?? 0) > CL_STRAY_TTL)) {
        // stray templates: the flash, and the pools only three levels deep (<share>/<folder>/my-*.xml — deeper
        // a media pool lists every episode); never the array, never a pool with a sleeping disk
        $pools = [];
        foreach ($roots as $name => $r) {
            if ($r['kind'] === 'pool' && !clPoolAsleep($name, $asleep) && !officeRootSkipped((string) $name)) {
                $pools[] = "/mnt/$name";
            }
        }
        $find = fn (array $where, int $depth, array $prune = []) => [array_merge(['nice', '-n', '10', 'find'], $where, ['-maxdepth', (string) $depth,
            '(', '-name', '.*', '-o', '-name', CL_TRASH_OLD . '*', '-o', '-name', CL_LEGACY, '-o', '-name', '*.sparsebundle', ...$prune, ')', '-prune',
            '-o', '-type', 'f', '-name', 'my-*.xml', '-print'])];
        clJobAdd('strays:flash', 'strays', $find(['/boot'], 6), 300);
        if ($pools) {
            clJobAdd('strays:pools', 'strays', $find($pools, 3, clStrayPrune($pools, officeSkipList()['shares'])), 600);
        }
    }
    if ($hired && $docker['ok'] && $ask !== '') {
        clBuildAsk($ask === 'click', $ask === 'click' ? CL_BUILD_WAIT : HOUSE_DOCKER_WAIT);
    }
    $state = clBuild();
    if ($hired) {
        // candidates are kept measured (their newest change decides); used folders only when asked
        foreach (array_merge($state['appdata']['list'], $state['vms']['list']) as $f) {
            if ($f['category'] !== 'used' && isset($f['parts'])) {
                foreach ($f['parts'] as $p) {
                    if (empty($p['file'])) {
                        clMeasureQueue($p['path'], CL_MEASURE_TTL);
                    }
                }
            }
        }
        foreach ($state['docker']['list'] as $e) {
            if ($e['kind'] === 'volume' && $e['category'] !== 'used' && $e['path']) {
                clMeasureQueue($e['path'], CL_MEASURE_TTL);
            }
        }
        foreach ($state['leftovers']['list'] as $e) {
            foreach ($e['parts'] as $p) {
                if (!$p['file'] && $p['snaps'] === null) {          // a dataset's size comes from ZFS
                    clMeasureQueue($p['path'], CL_MEASURE_TTL);
                }
            }
        }
        foreach ($state['trash']['runs'] as $run) {
            if (!$run['purging']) {
                clMeasureQueue($run['path'], PHP_INT_MAX);
                foreach ($run['items'] as $it) {
                    if ($it['zfs_path'] && !isset($raw['zfs_space'][$it['zfs'] ?? ''])) {
                        clMeasureQueue($it['zfs_path'], PHP_INT_MAX);
                    }
                }
            }
        }
    }
    foreach ($raw['trash'] as $run) {
        if ($run['purging'] && ($GLOBALS['clPurgeTries'][$run['path']] ?? 0) < 3) {
            clPurgeJob($run['path'], null);
        }
    }
    $state = clBuild();
    $state['duration_ms'] = (int) round((microtime(true) - $t0) * 1000);
    clWrite($state);
    return $state;
}

/** Pools and array disks: /mnt/<name> mounted with a real filesystem */
function clRoots(): array
{
    $roots = [];
    foreach (mountTable() as $m) {
        if (preg_match('#^/mnt/([^/]+)$#', $m['mount'], $x) && in_array($m['fs'], ['zfs', 'btrfs', 'xfs', 'ext4', 'reiserfs'], true)
            && !in_array($x[1], ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)) {
            $roots[$x[1]] ??= ['fs' => $m['fs'], 'kind' => preg_match('/^disk\d+$/', $x[1]) ? 'disk' : 'pool'];
        }
    }
    ksort($roots, SORT_NATURAL);
    return $roots;
}

function clShareCfg(string $share): array
{
    return $GLOBALS['clFresh']['share'][$share] ??= readCfg("/boot/config/shares/$share.cfg");
}

/** A pool sleeps when any of its disks does (cache, cache2, cache3 …) */
function clPoolAsleep(string $pool, array $asleep): bool
{
    if (preg_match('/^disk\d+$/', $pool)) {
        return $asleep[$pool] ?? false;              // an array disk is just itself (disk1 is not disk10)
    }
    foreach ($asleep as $disk => $sleeping) {
        if ($sleeping && preg_match('/^' . preg_quote($pool, '/') . '\d*$/', (string) $disk)) {
            return true;
        }
    }
    return false;
}

/** May this path be looked at without waking a disk? */
function clSafe(string $path): bool
{
    if (!str_starts_with($path, '/mnt/')) {
        return true;
    }
    $ctx = $GLOBALS['clCtx'];
    if (!preg_match('#^/mnt/([^/]+)(?:/([^/]+))?#', $path, $m)) {
        return false;
    }
    if ($m[1] === 'user' || $m[1] === 'user0') {
        if (!isset($m[2])) {
            return false;
        }
        $cfg = clShareCfg($m[2]);
        $pool = $cfg['shareCachePool'] ?? '';
        return ($cfg['shareUseCache'] ?? 'no') === 'only' && isset($ctx['roots'][$pool]) && !clPoolAsleep($pool, $ctx['asleep']);
    }
    return isset($ctx['roots'][$m[1]]) && !clPoolAsleep($m[1], $ctx['asleep']);
}

/** true / false, or null when looking would wake a disk */
function clExists(string $path): ?bool
{
    // a share that doesn't exist at all: gone, without asking any disk
    if (preg_match('#^/mnt/user0?/([^/]+)#', $path, $m)) {
        $GLOBALS['clFresh']['shares'] ??= array_keys(readCfg('/var/local/emhttp/shares.ini', true));
        if (!in_array($m[1], $GLOBALS['clFresh']['shares'], true) && !officeShareExists($m[1])) {
            return false;                              // a cfg alone is no share (a share removed by hand leaves it)
        }
    }
    return clSafe($path) ? file_exists($path) : null;
}

/**
 * Wakes the named array disks and pools — every disk of a pool (cache, cache2 …) —
 * with one block read from each, in parallel. @return list<string> the disks woken
 */
function clWake(array $names): array
{
    $commands = [];
    foreach (readCfg('/var/local/emhttp/disks.ini', true) as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $dev = $d['device'] ?? '';
        $wanted = false;
        foreach ($names as $n) {
            $wanted = $wanted || $name === $n || (!preg_match('/^disk\d+$/', $n) && preg_match('/^' . preg_quote($n, '/') . '\d*$/', $name));
        }
        if ($wanted && preg_match('/^[a-z0-9]+$/', $dev) && file_exists("/dev/$dev")) {
            $commands[$name] = ['dd', "if=/dev/$dev", 'of=/dev/null', 'bs=4096', 'count=1', 'iflag=direct'];
        }
    }
    if ($commands) {
        runAll($commands, 90);
        logLine('Dustdevil woke ' . implode(', ', array_keys($commands)) . ' to look at the shares on them');
    }
    return array_keys($commands);
}

// --------------------------------------------------------------------- docker

/** Docker's containers, images, volumes — every call through houseDocker() with its short wait: her look runs in the agent's round (B15) */
function clDocker(): array
{
    $out = ['ok' => false, 'enabled' => (readCfg('/boot/config/docker.cfg')['DOCKER_ENABLED'] ?? 'no') === 'yes', 'compose' => false,
            'silent' => false, 'containers' => [], 'images' => [], 'repos' => [], 'volumes' => [], 'by_id' => [], 'volume_info' => []];
    if (!bin('docker') || !file_exists('/var/run/docker.sock')) {
        return $out;
    }
    [$exit, $ids] = houseDocker(['ps', '-aq', '--no-trunc']);
    if ($exit !== 0) {
        return ['silent' => houseDockerSilent()] + $out;         // her tick looks again once it answers (clDockerBackTick())
    }
    $ids = array_values(array_filter(array_map('trim', explode("\n", $ids))));
    $data = [];
    if ($ids) {
        [$exit, $json] = houseDocker(array_merge(['inspect'], $ids));
        $data = $exit === 0 ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return ['silent' => houseDockerSilent()] + $out;
        }
    }
    foreach ($data as $c) {
        $name = ltrim((string) ($c['Name'] ?? ''), '/');
        $labels = (array) ($c['Config']['Labels'] ?? []);
        $binds = [];
        $volumes = [];
        foreach ((array) ($c['Mounts'] ?? []) as $m) {
            if (($m['Type'] ?? '') === 'bind' && !empty($m['Source'])) {
                $binds[] = (string) $m['Source'];
            } elseif (($m['Type'] ?? '') === 'volume' && !empty($m['Name'])) {
                $volumes[] = (string) $m['Name'];
            }
        }
        $out['containers'][$name] = [
            'name'      => $name,
            'state'     => (string) ($c['State']['Status'] ?? 'unknown'),
            'image'     => (string) ($c['Config']['Image'] ?? ''),
            'image_id'  => (string) ($c['Image'] ?? ''),
            'volumes'   => $volumes,
            'project'   => $labels['com.docker.compose.project'] ?? null,
            'files'     => array_values(array_filter(explode(',', (string) ($labels['com.docker.compose.project.config_files'] ?? '')))),
            'dockerman' => ($labels['net.unraid.docker.managed'] ?? '') === 'dockerman',
            'binds'     => $binds,
            'icon'      => array_key_exists(CL_ICON_LABEL, $labels) ? (string) $labels[CL_ICON_LABEL] : null,
            'service'   => isset($labels['com.docker.compose.service']) ? (string) $labels['com.docker.compose.service'] : null,
        ];
    }

    // every top-level image (dangling ones too): id => its tags, size, age
    [$exit, $list] = houseDocker(['image', 'ls', '--no-trunc', '--format', "{{.ID}}\t{{.Repository}}\t{{.Tag}}"]);
    foreach ($exit === 0 ? rows($list) : [] as $f) {
        if (count($f) < 3) {
            continue;
        }
        $out['by_id'][$f[0]] ??= ['id' => $f[0], 'refs' => [], 'bytes' => null, 'created' => null, 'pull' => null];
        if ($f[1] !== '<none>' && $f[2] !== '<none>') {
            $out['images'][clNormImage("$f[1]:$f[2]")] = ['ref' => "$f[1]:$f[2]", 'id' => $f[0], 'bytes' => null, 'used_by' => []];
            $out['by_id'][$f[0]]['refs'][] = "$f[1]:$f[2]";
        }
    }
    [$exit, $list] = houseDocker(['image', 'ls', '--no-trunc', '--filter', 'dangling=true', '--format', '{{.ID}}']);
    foreach ($exit === 0 ? rows($list) : [] as $f) {
        $out['by_id'][$f[0]] ??= ['id' => $f[0], 'refs' => [], 'bytes' => null, 'created' => null, 'pull' => null];
    }
    foreach ($data as $c) {                      // pinned by digest, these don't show up in "image ls" at all
        $id = (string) ($c['Image'] ?? '');
        if ($id !== '') {
            $out['by_id'][$id] ??= ['id' => $id, 'refs' => [], 'bytes' => null, 'created' => null, 'pull' => null];
        }
    }
    if ($out['by_id']) {
        [$exit, $sizes] = houseDocker(array_merge(['image', 'inspect', '--format', "{{.Id}}\t{{.Size}}\t{{.Created}}\t{{json .RepoDigests}}"], array_keys($out['by_id'])));
        foreach ($exit === 0 ? rows($sizes) : [] as $f) {
            if (count($f) >= 3 && isset($out['by_id'][$f[0]])) {
                $out['by_id'][$f[0]]['bytes'] = (int) $f[1];
                $out['by_id'][$f[0]]['created'] = strtotime($f[2]) ?: null;
                $out['by_id'][$f[0]]['pull'] = clImagePull($f[0], $out['by_id'][$f[0]]['refs'], $f[3] ?? '');
            }
        }
        foreach ($out['images'] as &$img) {
            $img['bytes'] = $out['by_id'][$img['id']]['bytes'] ?? null;
        }
        unset($img);
    }
    // a container's image counts as there, even when its tag moved on
    foreach ($out['containers'] as $c) {
        $ref = clNormImage($c['image']);
        $out['images'][$ref] ??= ['ref' => $c['image'], 'id' => null, 'bytes' => null, 'used_by' => []];
        $out['images'][$ref]['used_by'][] = $c['name'];
    }
    foreach (array_keys($out['images']) as $ref) {
        $out['repos'][clRepo($ref)] = true;
    }

    [$exit, $vols] = houseDocker(['volume', 'ls', '--format', "{{.Name}}\t{{.Label \"com.docker.compose.project\"}}"]);
    foreach ($exit === 0 ? rows($vols) : [] as $f) {
        $out['volumes'][$f[0]] = $f[1] ?? '';
    }
    if ($out['volumes']) {
        [$exit, $json] = houseDocker(array_merge(['volume', 'inspect'], array_map('strval', array_keys($out['volumes']))));
        foreach ($exit === 0 ? (json_decode($json, true) ?: []) : [] as $v) {
            $labels = (array) ($v['Labels'] ?? []);
            $out['volume_info'][(string) $v['Name']] = [
                'path'      => (string) ($v['Mountpoint'] ?? ''),
                'created'   => strtotime((string) ($v['CreatedAt'] ?? '')) ?: null,
                'anonymous' => array_key_exists('com.docker.volume.anonymous', $labels) || preg_match('/^[0-9a-f]{64}$/', (string) $v['Name']) === 1,
                'project'   => $labels['com.docker.compose.project'] ?? null,
                'driver'    => (string) ($v['Driver'] ?? 'local'),
                'options'   => array_map('strval', array_filter((array) ($v['Options'] ?? []), 'is_scalar')),
            ];
        }
    }
    $out['compose'] = houseDocker(['compose', 'version'])[0] === 0;
    $out['ok'] = !houseDockerSilent();          // one of the lists got no answer: not a look to judge by (B15)
    $out['silent'] = !$out['ok'];
    return $out;
}

/**
 * Can this image be downloaded again? By what Docker says of its registry digests (`docker image inspect`, RepoDigests): one
 * is there = it came from a registry or went to one (true), none = built or loaded on this server (false). null, not known:
 * no name, no answer - and Docker's containerd image store, which writes a digest next to every name, a built image's too:
 * there the digest is the image's own id (moby daemon/containerd/image_inspect.go), and says nothing of where it came from.
 */
function clImagePull(string $id, array $refs, string $json): ?bool
{
    $digests = json_decode($json, true);
    if (!$refs || ($digests === null && trim($json) !== 'null')) {
        return null;
    }
    $digests = array_filter((array) $digests, 'is_string');
    return array_filter($digests, fn (string $d) => str_ends_with($d, "@$id")) ? null : $digests !== [];
}

/** nginx, library/nginx, docker.io/nginx:latest … all the same image */
function clNormImage(string $image): string
{
    $i = strtolower(preg_replace('/@sha256:.*$/', '', trim($image)));
    $i = preg_replace(['#^(docker\.io|index\.docker\.io)/#', '#^library/#'], '', $i);
    $slash = strrpos($i, '/');
    return str_contains($slash === false ? $i : substr($i, $slash + 1), ':') ? $i : "$i:latest";
}

function clRepo(string $ref): string
{
    return preg_replace('#:[^:/]*$#', '', $ref);
}

/** yes / other_tag / no */
function clImageLocal(string $image, array $docker): string
{
    if ($image === '') {
        return 'no';
    }
    $ref = clNormImage($image);
    return isset($docker['images'][$ref]) ? 'yes' : (isset($docker['repos'][clRepo($ref)]) ? 'other_tag' : 'no');
}

/** Paths under /mnt in a text, without ":/container" or ":ro" behind them */
function clMntPaths(string $text): array
{
    preg_match_all('#/mnt/[^\s"\'<>,;|`]+#', $text, $m);
    $out = [];
    foreach ($m[0] as $p) {
        $p = rtrim(preg_replace('/:.*$/', '', $p), '/)]}');
        if ($p !== '') {
            $out[$p] = true;
        }
    }
    return array_keys($out);
}

// --------------------------------------------------------------------- templates

function clTemplates(array $docker): array
{
    $files = glob(CL_TEMPLATES . '/my-*.xml') ?: [];
    sort($files);
    $parsed = [];
    $best = [];
    foreach ($files as $f) {
        $xml = (string) @file_get_contents($f, false, null, 0, 1 << 20);
        $field = function (string $tag) use ($xml): string {
            return preg_match('#<' . $tag . '>([^<]*)</' . $tag . '>#', $xml, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1)) : '';
        };
        preg_match_all('#<Config\b[^>]*\bType="Path"[^>]*>([^<]*)</Config>#', $xml, $pm);
        $name = $field('Name');
        $parsed[$f] = [
            'name'      => $name,
            'image'     => $field('Repository'),
            'network'   => $field('Network'),
            'webui'     => $field('WebUI'),
            'support'   => $field('Support'),
            'installed' => (int) $field('DateInstalled') ?: null,
            'mtime'     => (int) @filemtime($f),
            'bytes'     => (int) @filesize($f),
            'counts'    => ['paths' => substr_count($xml, 'Type="Path"'), 'ports' => substr_count($xml, 'Type="Port"'),
                            'vars' => substr_count($xml, 'Type="Variable"')],
            'paths'     => array_values(array_unique(array_filter(array_map(fn ($p) => trim(html_entity_decode($p, ENT_QUOTES | ENT_XML1)), $pm[1]),
                                                                  fn ($p) => str_starts_with($p, '/')))),
            'mnt'       => clMntPaths(html_entity_decode($xml, ENT_QUOTES | ENT_XML1)),
        ];
        if ($name !== '' && (!isset($best[$name]) || $parsed[$f]['mtime'] > $parsed[$best[$name]]['mtime'])) {
            $best[$name] = $f;
        }
    }

    $out = [];
    foreach ($parsed as $f => $t) {
        $c = $t['name'] !== '' ? ($docker['containers'][$t['name']] ?? null) : null;
        $local = clImageLocal($t['image'], $docker);
        if (!$docker['ok']) {
            $category = 'unknown';
        } elseif ($t['name'] === '') {
            $category = 'noname';
        } elseif ($best[$t['name']] !== $f) {
            $category = 'duplicate';
        } elseif ($c) {
            $category = 'in_use';
        } else {
            $category = $local !== 'no' ? 'unused' : 'leftover';
        }
        $img = $docker['images'][clNormImage($t['image'])] ?? null;
        $out[] = [
            'id'        => 'template:' . basename($f),
            'file'      => basename($f),
            'path'      => $f,
            'category'  => $category,
            'container' => $c ? ['name' => $c['name'], 'state' => $c['state'],
                                 'origin' => $c['project'] ? 'compose' : ($c['dockerman'] ? 'dockerman' : 'other'), 'project' => $c['project']] : null,
            'image_local' => $local,
            'image_bytes' => $img['bytes'] ?? null,
            'image_used_by' => $img['used_by'] ?? [],
            'newer'     => $category === 'duplicate' ? basename($best[$t['name']]) : null,
            'paths'     => array_map(fn ($p) => ['path' => $p, 'exists' => clExists($p)], $t['paths']),
        ] + $t;
    }
    return $out;
}

/** One field of a template's XML */
function clXmlField(string $file, string $tag): string
{
    $xml = (string) @file_get_contents($file, false, null, 0, 1 << 20);
    return preg_match('#<' . $tag . '>([^<]*)</' . $tag . '>#', $xml, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1)) : '';
}

/**
 * Stray templates found by the background search, judged against Unraid's
 * own folder (like the cleanup script did):
 *   only_here    Unraid doesn't have it — take it over, or put it away
 *   copy         the same file is in Unraid's folder
 *   older        Unraid's folder has a newer version
 *   name_exists  Unraid's folder has a template with this <Name>
 *   newer        this one is newer than Unraid's — look yourself
 */
function clStrays(array $cache, array $docker): array
{
    $files = [];
    $names = [];
    foreach (glob(CL_TEMPLATES . '/my-*.xml') ?: [] as $f) {
        $files[basename($f)] = $f;
        $n = clXmlField($f, 'Name');
        if ($n !== '') {
            $names[$n] = $f;
        }
    }
    $out = [];
    foreach ($cache['strays']['paths'] ?? [] as $path) {
        if (!clSafe($path) || !is_file($path) || is_link($path)) {
            continue;
        }
        $base = basename($path);
        $name = clXmlField($path, 'Name');
        $canon = $files[$base] ?? null;
        if ($canon) {
            $loc = md5_file($canon) === md5_file($path) ? 'copy' : (filemtime($path) > filemtime($canon) ? 'newer' : 'older');
        } else {
            $loc = $name !== '' && isset($names[$name]) ? 'name_exists' : 'only_here';
        }
        $out[] = [
            'id' => "stray:$path", 'kind' => 'stray', 'file' => $base, 'name' => $name, 'path' => $path, 'dir' => dirname($path),
            'category' => "stray_$loc", 'loc' => $loc, 'canonical' => $canon ?? ($names[$name] ?? null),
            'image' => clXmlField($path, 'Repository'), 'container' => $name !== '' && isset($docker['containers'][$name]),
            'mtime' => (int) @filemtime($path), 'bytes' => (int) @filesize($path), 'why' => null, 'force' => false,
        ];
    }
    usort($out, fn ($a, $b) => strnatcasecmp($a['path'], $b['path']));
    return $out;
}

/** The storeroom for a stray template: on the flash, or in the share it lies in */
function clStrayTrash(string $path): string
{
    if (under($path, '/boot')) {
        return CL_FLASH . '/' . CL_TRASH;
    }
    if (preg_match('#^(/mnt/[^/]+/[^/]+)/#', $path, $m) && !preg_match('#^/mnt/(user0?|disks|remotes|addons|rootshare)/#', $path)) {
        return $m[1] . '/' . CL_TRASH;
    }
    throw new Problem('cleanup_move_failed', ['path' => $path, 'detail' => '']);
}

// --------------------------------------------------------------------- compose stacks

function clComposeRoot(): string
{
    $v = trim((string) (readCfg(CL_COMPOSE_CFG)['PROJECTS_FOLDER'] ?? ''));
    return rtrim($v !== '' ? $v : CL_COMPOSE_DEF, '/');
}

/** The same as compose_manager_sanitize_project_name() in Compose Manager (Plus) */
function clProjectName(string $s): string
{
    $s = strtolower(trim(str_replace("\n", ' ', $s)));
    $s = preg_replace(['/[^a-z0-9_-]/', '/_+/', '/-+/', '/^[_-]+/', '/[_-]+$/'], ['_', '_', '-', '', ''], $s);
    return $s !== '' ? $s : 'compose';
}

function clMeta(string $dir, string $file): string
{
    return trim((string) @file_get_contents("$dir/$file", false, null, 0, 65536));
}

function clEnvVars(?string $file): array
{
    $vars = [];
    foreach ($file ? (@file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
            $v = trim($m[2]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $vars[$m[1]] = $v;
        }
    }
    return $vars;
}

/** ${VAR}, ${VAR:-default}, ${VAR-default} — only for stacks "docker compose config" can't read */
function clResolveVars(string $s, array $vars): string
{
    return preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)(?:(:?-)([^}]*))?\}/', function (array $m) use ($vars): string {
        $v = $vars[$m[1]] ?? null;
        $op = $m[2] ?? '';
        if (($op === ':-' && ($v === null || $v === '')) || ($op === '-' && $v === null)) {
            return $m[3] ?? '';
        }
        return (string) $v;
    }, $s);
}

function clStacks(array $docker, array &$cache): array
{
    $root = clComposeRoot();
    $out = ['root' => $root, 'exists' => is_dir($root), 'list' => []];
    if (!$out['exists']) {
        return $out;
    }
    $stacks = [];
    $resolve = [];
    foreach (glob("$root/*", GLOB_ONLYDIR) ?: [] as $d) {
        $folder = basename($d);
        if ($folder[0] === '.' || storeroomName($folder) || $folder === CL_LEGACY || str_starts_with($folder, '_quarantaene-')) {
            continue;
        }
        $display = clMeta($d, 'name') ?: $folder;
        $project = clMeta($d, 'project_name') ?: clProjectName($folder);
        $alts = array_values(array_unique(array_diff([clProjectName($folder), clProjectName(clMeta($d, 'name') ?: $folder)], [$project])));

        $indirect = clMeta($d, 'indirect');
        $src = $d;
        $file = null;
        $reachable = true;
        if ($indirect !== '') {
            if (!clSafe($indirect)) {
                $reachable = false;
            } elseif (clMeta($d, 'indirect_mode') === 'file' || is_file($indirect)) {
                $src = dirname($indirect);
                $file = is_file($indirect) ? $indirect : null;
            } else {
                $src = $indirect;
            }
        }
        if ($reachable && $file === null) {
            foreach (CL_COMPOSE_FILES as $n) {
                if (is_file("$src/$n")) {
                    $file = "$src/$n";
                    break;
                }
            }
        }
        $env = null;
        $envPath = clMeta($d, 'envpath');
        if ($envPath !== '') {
            $envPath = str_starts_with($envPath, '/') ? $envPath : "$d/$envPath";
            $env = clSafe($envPath) && is_file($envPath) ? $envPath : null;
        }
        if ($env === null && $reachable && is_file("$src/.env")) {
            $env = "$src/.env";
        }
        $override = null;
        foreach ($reachable ? CL_OVERRIDE_FILES : [] as $n) {
            if ($src !== $d && is_file("$src/$n")) {
                $override = "$src/$n";
                break;
            }
            if (is_file("$d/$n")) {
                $override = "$d/$n";
                break;
            }
        }

        $members = [];
        foreach ($docker['containers'] as $c) {
            if ($c['project'] !== null && ($c['project'] === $project || in_array($c['project'], $alts, true))) {
                $members[] = ['name' => $c['name'], 'state' => $c['state']];
            }
        }
        $sig = md5(json_encode(array_map(fn ($f) => $f ? [$f, @filemtime($f), @filesize($f)] : null, [$file, $override, $env])));
        $stacks[$folder] = [
            'id'        => "stack:$folder",
            'folder'    => $folder,
            'dir'       => $d,
            'name'      => $display,
            'project'   => $project,
            'alts'      => $alts,
            'indirect'  => $indirect !== '' ? $indirect : null,
            'reachable' => $reachable,
            'src'       => $src,
            'file'      => $file,
            'override'  => $override,
            'env'       => $env,
            'autostart' => clMeta($d, 'autostart') === 'true',
            'containers' => $members,
            'bytes'     => clDirBytes($d),
            'mtime'     => $file ? (int) @filemtime($file) : (int) @filemtime($d),
            'sig'       => $sig,
        ];
        if ($file && $docker['compose'] && ($cache['compose'][$folder]['sig'] ?? null) !== $sig) {
            $resolve[$folder] = array_merge(['docker'], clComposeArgs($stacks[$folder]), ['config']);
        }
    }
    // "docker compose config" resolves paths and images the way compose itself does (with the .env)
    foreach ($resolve ? runAll($resolve, 20) : [] as $folder => [$exit, $text]) {
        $cache['compose'][$folder] = $exit === 0 && trim($text) !== ''
            ? ['sig' => $stacks[$folder]['sig'], 'ok' => true, 'paths' => clMntPaths($text), 'images' => clImageLines($text)]
            : ['sig' => $stacks[$folder]['sig'], 'ok' => false, 'paths' => [], 'images' => []];
    }
    $cache['compose'] = array_intersect_key($cache['compose'] ?? [], $stacks);

    foreach ($stacks as $folder => $s) {
        $resolved = ($cache['compose'][$folder]['ok'] ?? false) && ($cache['compose'][$folder]['sig'] ?? '') === $s['sig'];
        if ($resolved) {
            $paths = $cache['compose'][$folder]['paths'];
            $images = $cache['compose'][$folder]['images'];
        } else {
            $vars = clEnvVars($s['env']);
            $text = '';
            foreach ([$s['file'], $s['override']] as $f) {
                $text .= $f ? (string) @file_get_contents($f, false, null, 0, 1 << 20) . "\n" : '';
            }
            if (!$s['file'] && $s['reachable']) {
                foreach (glob($s['dir'] . '/*') ?: [] as $f) {
                    $text .= is_file($f) ? (string) @file_get_contents($f, false, null, 0, 65536) . "\n" : '';
                }
            }
            $text = clResolveVars(preg_replace('/(^|\s)#.*$/m', '$1', $text), $vars);     // comments are no use
            $paths = clMntPaths($text . "\n" . implode("\n", $vars));
            $images = clImageLines($text);
        }
        $volumes = [];
        foreach ($docker['volumes'] as $v => $proj) {
            if ($proj !== '' && ($proj === $s['project'] || in_array($proj, $s['alts'], true))) {
                $volumes[] = (string) $v;
            }
        }
        $imgs = array_map(fn ($i) => ['ref' => $i, 'local' => clImageLocal($i, $docker),
                                      'bytes' => $docker['images'][clNormImage($i)]['bytes'] ?? null], $images);
        $local = count(array_filter($imgs, fn ($i) => $i['local'] !== 'no'));
        if (!$docker['ok'] || !$s['reachable']) {
            $category = 'unknown';
        } elseif (!$s['file']) {
            $category = 'broken';
        } elseif ($s['containers']) {
            $category = 'in_use';
        } elseif ($local || $volumes) {
            $category = 'unused';
        } else {
            $category = 'leftover';
        }
        $out['list'][] = $s + [
            'category' => $category,
            'resolved' => $resolved,
            'paths'    => $paths,
            'images'   => $imgs,
            'volumes'  => $volumes,
        ];
    }
    return $out;
}

function clImageLines(string $text): array
{
    preg_match_all('/^\s*image:\s*["\']?([^"\'\s#]+)/m', $text, $m);
    return array_values(array_unique($m[1]));
}

/** The arguments Compose Manager uses for a stack */
function clComposeArgs(array $s): array
{
    $args = ['compose', '--project-directory', $s['src'], '-f', $s['file']];
    if ($s['override']) {
        array_push($args, '-f', $s['override']);
    }
    if ($s['env']) {
        array_push($args, '--env-file', $s['env']);
    }
    array_push($args, '-p', $s['project']);
    return $args;
}

/** Size of a small folder (a stack's), counted in PHP */
function clDirBytes(string $dir): int
{
    $bytes = 0;
    $n = 0;
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $bytes += $f->getSize();
            }
            if (++$n > 5000) {
                break;
            }
        }
    } catch (Throwable) {
        // unreadable: as far as we got
    }
    return $bytes;
}

/** Compose projects started from files outside Compose Manager: what they mention */
function clForeignCompose(array $docker): array
{
    $root = clComposeRoot();
    $found = [];
    foreach ($docker['containers'] as $c) {
        foreach ($c['files'] as $f) {
            if ($c['project'] === null || under($f, $root) || isset($found[$c['project']][$f]) || !clSafe($f) || !is_file($f)) {
                continue;
            }
            $text = (string) @file_get_contents($f, false, null, 0, 1 << 20);
            foreach (array_merge([dirname($f) . '/.env'], glob(dirname($f) . '/*.env') ?: []) as $e) {
                $text .= is_file($e) ? "\n" . (string) @file_get_contents($e, false, null, 0, 65536) : '';
            }
            $found[$c['project']][$f] = array_merge(clMntPaths($text), [dirname($f)]);
        }
    }
    return $found;
}

// --------------------------------------------------------------------- User Scripts

/** The User Scripts plugin's scripts, with what tells whether they are still in use */
function clUserScripts(): array
{
    $up = (float) explode(' ', (string) @file_get_contents('/proc/uptime'))[0];
    $out = ['installed' => is_dir(CL_US_SCRIPTS), 'boot' => $up > 0 ? time() - (int) $up : null, 'list' => []];
    $schedule = json_decode((string) @file_get_contents(US_SCHEDULE), true) ?: [];
    $now = time();
    foreach ($out['installed'] ? (glob(CL_US_SCRIPTS . '/*', GLOB_ONLYDIR) ?: []) : [] as $dir) {
        $id = basename($dir);
        $file = "$dir/script";
        $exists = is_file($file);
        $text = $exists ? (string) @file_get_contents($file, false, null, 0, 65536) : '';
        $plan = is_array($schedule[$file] ?? null) ? $schedule[$file] : [];
        $freq = (string) ($plan['frequency'] ?? 'disabled');
        $description = trim((string) @file_get_contents("$dir/description"));
        if ($description === '' && preg_match('/^#\s*description=(.*)$/m', $text, $m)) {
            $description = trim($m[1]);
        }
        // paths it names, comments left out (the same rule her «where is what» follows, waUserScripts())
        preg_match_all('#(?<![\w$}])(/(?:mnt|boot)/[^\s"\'`;|&<>(){}$]+)#', preg_replace('/^\s*#.*$/m', '', $text), $pm);
        $paths = [];
        foreach (array_slice(array_unique(array_map(fn ($p) => rtrim($p, '/.,;:'), $pm[1])), 0, 40) as $p) {
            $paths[] = ['path' => $p, 'exists' => clExists($p)];
        }
        $dead = count(array_filter($paths, fn ($p) => $p['exists'] === false));
        $pid = (int) @file_get_contents(CL_US_TMP . "/running/$id");
        $running = $pid > 1 && is_dir("/proc/$pid");
        $lastRun = @filemtime(CL_US_TMP . "/tmpScripts/$id/log.txt") ?: null;
        $mtime = $exists ? (int) @filemtime($file) : (int) @filemtime($dir);
        $scheduled = $freq !== 'disabled' && $freq !== '';
        if (!$exists) {
            $category = 'broken';
        } elseif ($scheduled || $running || $lastRun || $mtime > $now - CL_FRESH_DAYS * 86400) {
            $category = 'used';
        } else {
            $category = $dead ? 'dead' : 'idle';
        }
        $out['list'][] = [
            'id' => "userscript:$id", 'kind' => 'userscript', 'name' => trim((string) @file_get_contents("$dir/name")) ?: $id, 'folder' => $id,
            'dir' => $dir, 'path' => $file, 'exists' => $exists, 'description' => $description, 'category' => $category,
            'frequency' => $freq, 'cron' => trim((string) ($plan['custom'] ?? '')) ?: null, 'running' => $running, 'last_run' => $lastRun,
            'mtime' => $mtime, 'bytes' => $exists ? (int) @filesize($file) : 0, 'paths' => $paths, 'dead' => $dead,
            'why' => $running ? 'running' : ($scheduled ? 'scheduled' : null), 'force' => false,
        ];
    }
    usort($out['list'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $out;
}

// --------------------------------------------------------------------- share settings without their share

/** Where Unraid keeps every share's settings (the tests point it elsewhere) */
function clShareCfgDir(): string
{
    return (string) ($GLOBALS['clShareCfgDir'] ?? CL_SHARE_CFGS);
}

/**
 * Her room «On the flash» (2026-10-12, helmi1987's finding): every /boot/config/shares/<name>.cfg — `stale` when Unraid
 * doesn't know that share any more (a share removed by hand leaves its .cfg; officeShareExists(): shares.ini, then
 * /mnt/user/<name>, never a disk), `used` while it does (why `share_known`: never put away), `unknown` while the array
 * isn't started (why `shares_unknown`: Unraid can't tell). Each with its mtime and its storage lines. Plain files only.
 * `pool_gone`: the pools its storage lines name (shareCachePool, shareCachePool2 — not with shareUseCache="no") that Unraid
 * has no more (/boot/config/pools/<name>.cfg): writing into the share there fails with «no medium found» (ENOMEDIUM) —
 * whether the share is still there or not (a write to /mnt/user/<name> makes it again). Only said, never changed: the user
 * picks a pool in Unraid's share settings. $known/$exists/$pools: the tests' stand-ins.
 */
function clShareCfgs(?string $dir = null, ?bool $known = null, ?callable $exists = null, ?array $pools = null): array
{
    $dir ??= clShareCfgDir();
    $known ??= officeSharesKnown();
    $exists ??= fn (string $name): bool => officeShareExists($name);
    $pools ??= clPoolNames();
    $list = [];
    foreach (glob("$dir/*.cfg") ?: [] as $file) {
        $name = basename($file, '.cfg');
        if (is_link($file) || !is_file($file) || !preg_match('/^[^\/\x00-\x1f\x7f]{1,255}$/D', $name)) {
            continue;
        }
        $cfg = readCfg($file);
        $category = !$known ? 'unknown' : ($exists($name) ? 'used' : 'stale');
        $list[] = [
            'id' => "sharecfg:$name", 'kind' => 'sharecfg', 'name' => $name, 'file' => "$name.cfg", 'path' => $file,
            'mtime' => (int) @filemtime($file) ?: null, 'bytes' => (int) @filesize($file),
            'use_cache' => $cfg['shareUseCache'] ?? null, 'pool' => $cfg['shareCachePool'] ?? null, 'pool2' => $cfg['shareCachePool2'] ?? null,
            'comment' => (string) ($cfg['shareComment'] ?? ''), 'category' => $category, 'pool_gone' => clShareCfgPoolsGone($cfg, $pools),
            'why' => match ($category) { 'stale' => null, 'used' => 'share_known', default => 'shares_unknown' },
            'force' => false, 'used_by' => [], 'notes' => [],
        ];
    }
    usort($list, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return ['dir' => $dir, 'known' => $known, 'list' => $list];
}

/** Unraid's pools: the names of /boot/config/pools/<name>.cfg (plain files) — flash only, never a disk */
function clPoolNames(string $dir = '/boot/config/pools'): array
{
    $names = [];
    foreach (glob("$dir/*.cfg") ?: [] as $f) {
        if (is_file($f) && !is_link($f)) {
            $names[] = basename($f, '.cfg');
        }
    }
    return $names;
}

/** The pools a share's settings use that aren't among $pools (none with shareUseCache="no": the array only; "only": no secondary) */
function clShareCfgPoolsGone(array $cfg, array $pools): array
{
    $use = $cfg['shareUseCache'] ?? 'no';
    if ($use === 'no') {
        return [];
    }
    $named = array_unique(array_filter([(string) ($cfg['shareCachePool'] ?? ''), $use === 'only' ? '' : (string) ($cfg['shareCachePool2'] ?? '')], 'strlen'));
    return array_values(array_diff($named, $pools));
}

// --------------------------------------------------------------------- pictures

/**
 * Every container and its picture, found the way Unraid's Docker page finds it
 * (DockerClient::getAllInfo() and getIcon(), 7.3): a template (templates-user,
 * then its default folder, by file name) whose <Name> is the container's name
 * and whose <Repository> its image gives its <Icon>; without one, the label
 * net.unraid.docker.icon. Unraid downloads that once into <name>-icon.png and
 * remembers the path in docker.json — question.png there means it found none
 * or couldn't load it. Read only; no network (pictures are checked in the
 * background, see clIconQueue()).
 *
 *   category  ok        Unraid shows a picture
 *             template  none, set in its user template (shown at once)
 *             compose   none, set in its Compose Manager override file
 *                       (lasting from the stack's next Compose Up)
 *             none      neither — only re-creating the container would help
 */
function clIcons(array $docker, array $stacks): array
{
    if (!$docker['ok'] || !$docker['containers']) {
        return [];
    }
    $templates = clIconTemplates();
    $shown = readJson(CL_DM_JSON) ?? [];
    $byProject = [];
    foreach ($stacks['list'] as $s) {
        foreach (array_merge([$s['project']], $s['alts']) as $p) {
            $byProject[$p] ??= $s;
        }
    }
    $ca = null;
    $folder = null;
    $out = [];
    foreach ($docker['containers'] as $name => $c) {
        $name = (string) $name;
        $tag = clImageTag($c['image']);
        $tpl = null;
        foreach ($templates as $t) {
            if ($t['name'] === $name && $t['repo'] !== '' && clImageTag($t['repo']) === $tag) {
                $tpl = $t;                         // the first one, like Unraid — even when its <Icon> is empty
                break;
            }
        }
        $value = $tpl && $tpl['icon'] !== '' ? $tpl['icon'] : (string) ($c['icon'] ?? '');
        $from = $tpl && $tpl['icon'] !== '' ? 'template' : ($value !== '' ? 'label' : null);

        // what Unraid shows now: the path it remembered, or (not looked yet) its copy or something it can download
        $web = is_string($shown[$name]['icon'] ?? null) ? $shown[$name]['icon'] : null;
        if ($web === null) {
            $pic = clIsPicture(CL_DM_RAM . "/$name-icon.png") || clIsPicture(CL_DM_DISK . "/$name-icon.png")
                || preg_match('#^(https?|file)://#i', $value) === 1;
        } else {
            $pic = $web !== '' && $web !== CL_DM_FALLBACK_WEB && clIsPicture(is_file($web) ? $web : CL_DOCROOT . $web);
        }

        $how = 'none';
        $why = null;
        $override = null;
        $stack = null;
        if ($tpl && dirname($tpl['path']) === CL_TEMPLATES && preg_match('/^my-.+\.xml$/', basename($tpl['path']))) {
            $how = 'template';
        } elseif ($c['project'] !== null && isset($byProject[$c['project']])) {
            $how = 'compose';
            $stack = $byProject[$c['project']];
            [$override, $why] = clIconOverride($stack, $c['service']);
        } else {
            $why = $tpl || $c['dockerman'] ? 'no_template' : ($c['project'] !== null ? 'no_stack' : 'plain');
        }

        $candidates = [];
        if (!$pic) {
            $local = clIconLocal($value);
            if ($local !== null) {
                $candidates[] = ['url' => $local, 'source' => 'local', 'detail' => substr($local, 7)];
            }
            foreach (clIconUploads($name) as $file) {           // uploaded for it before (and put back since)
                $candidates[] = ['url' => "file://$file", 'source' => 'office', 'detail' => $file];
            }
            [$exact, $loose] = clIconRepo($c['image']);
            if (preg_match(CL_ICON_TIMEMACHINE, "$name $loose")) {
                if (clIconLocal(CL_ICON_TIMEMACHINE_FILE) !== null) {
                    $candidates[] = ['url' => 'file://' . CL_ICON_TIMEMACHINE_FILE, 'source' => 'timemachine', 'detail' => CL_ICON_TIMEMACHINE_FILE];
                }
                foreach (CL_ICON_TIMEMACHINE_URLS as $url) {
                    $candidates[] = ['url' => $url, 'source' => 'timemachine', 'detail' => (string) parse_url($url, PHP_URL_HOST)];
                }
            }
            $folder ??= clIconFolder();
            foreach (clIconFolderMatches($loose, $name, $folder) as $file) {
                $local = clIconLocal(CL_DM_IMAGES . "/$file");
                if ($local !== null) {
                    $candidates[] = ['url' => $local, 'source' => 'dockerman', 'detail' => substr($local, 7)];
                }
            }
            $ca ??= clCaIcons();
            $hits = $ca['exact'][$exact] ?? $ca['loose'][$loose] ?? [];
            arsort($hits);                         // the picture most of its apps in the feed use first
            foreach (array_slice(array_keys($hits), 0, 2) as $url) {
                $candidates[] = ['url' => (string) $url, 'source' => 'ca', 'detail' => $exact];
            }
            $slug = clIconTableSlug($loose);
            if ($slug !== null) {
                $candidates[] = ['url' => CL_ICON_CDN . "$slug.png", 'source' => 'table', 'detail' => $slug];
            }
            foreach (clIconGuesses($loose) as $g) {
                $candidates[] = ['url' => CL_ICON_CDN . "$g.png", 'source' => 'guess', 'detail' => $g];
            }
            $seen = [];
            $candidates = array_values(array_filter($candidates, function (array $x) use (&$seen): bool {
                $new = !isset($seen[$x['url']]);
                $seen[$x['url']] = true;
                return $new;
            }));
        }
        $out[] = [
            'id'          => "icon:$name",
            'kind'        => 'icon',
            'target'      => 'container',
            'name'        => $name,
            'image'       => $c['image'],
            'state'       => $c['state'],
            'category'    => $pic ? 'ok' : $how,
            'status'      => $pic ? 'ok' : ($value === '' ? 'missing' : 'broken'),
            'value'       => $value,
            'value_from'  => $from,
            'shown'       => $pic ? $web : null,
            'template'    => $tpl['path'] ?? null,
            'template_id' => $how === 'template' ? 'template:' . basename($tpl['path']) : null,
            'project'     => $stack['folder'] ?? null,
            'service'     => $c['service'],
            'override'    => $override,
            'path'        => $how === 'template' ? $tpl['path'] : $override,
            'why'         => $pic ? null : $why,
            'candidates'  => $candidates,
            'force'       => false,
        ];
    }
    $out = array_merge($out, clIconStacks($stacks, $out));
    usort($out, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $out;
}

/**
 * Compose Manager's own picture of each stack: icon_url in the stack's folder,
 * shown in front of the stack's row on Unraid's Docker page («?» without one).
 * A stack with containers whose icon_url is missing, empty or points nowhere
 * gets a row of its own, proposing its main app's picture (clIconMainRank():
 * never its database or cache) — the picture that container shows, then those
 * of its other apps, then the ones found for the main app when it has none.
 * A picture on this server (or uploaded) is copied into the stack's folder
 * first: Compose Manager only shows files from there or under /mnt.
 * $icons: the containers' rows of clIcons().
 *
 *   category  ok     Compose Manager shows a picture for the stack
 *             stack  none, written into its icon_url (shown at once)
 */
function clIconStacks(array $stacks, array $icons): array
{
    $byName = array_column($icons, null, 'name');
    $out = [];
    foreach ($stacks['list'] as $s) {
        if (!$s['containers']) {
            continue;                              // nothing to take a picture from
        }
        $folder = $s['folder'];
        [$status, $value] = clStackIconStatus($s['dir']);
        $copy = clStackIconCopyOk($s['dir']);
        $ranked = [];
        foreach ($s['containers'] as $m) {
            $c = $byName[$m['name']] ?? null;
            $rank = $c !== null ? clIconMainRank(['project' => $folder] + $c) : null;
            if ($rank !== null) {
                $ranked[] = [$rank, $c];
            }
        }
        usort($ranked, fn ($a, $b) => $a[0] <=> $b[0] ?: strnatcasecmp($a[1]['name'], $b[1]['name']));
        $candidates = [];
        if ($status !== 'ok') {
            foreach ($ranked as [, $c]) {
                $url = $c['category'] === 'ok' ? clStackIconFrom($c, $copy) : null;
                if ($url !== null) {
                    $candidates[] = ['url' => $url, 'source' => 'stack_app', 'detail' => $c['name']];
                }
            }
            $main = $ranked[0][1] ?? null;
            foreach ($main !== null && $main['category'] !== 'ok' ? $main['candidates'] : [] as $x) {
                if ($copy || !str_starts_with($x['url'], 'file://')) {
                    $candidates[] = $x;
                }
            }
            $seen = [];
            $candidates = array_values(array_filter($candidates, function (array $x) use (&$seen): bool {
                $new = !isset($seen[$x['url']]);
                $seen[$x['url']] = true;
                return $new;
            }));
        }
        $shown = null;
        if ($status === 'ok') {
            $shown = str_starts_with($value, '/') ? "file://$value" : (strlen($value) <= 65536 ? $value : null);
        }
        $out[] = [
            'id'          => "iconstack:$folder",
            'kind'        => 'icon',
            'target'      => 'stack',
            'name'        => $s['name'],
            'folder'      => $folder,
            'image'       => '',
            'state'       => '',
            'containers'  => $s['containers'],
            'main'        => $ranked[0][1]['name'] ?? null,
            'category'    => $status === 'ok' ? 'ok' : 'stack',
            'status'      => $status === 'ok' ? 'ok' : ($status === 'broken' ? 'broken' : 'missing'),
            'value'       => $value === null ? '' : substr($value, 0, 1000),
            'value_from'  => null,
            'shown'       => $shown,
            'template'    => null,
            'template_id' => null,
            'project'     => $folder,
            'service'     => null,
            'override'    => null,
            'path'        => $s['dir'] . '/icon_url',
            'dir'         => $s['dir'],
            'copy_ok'     => $copy,
            'why'         => null,
            'candidates'  => $candidates,
            'force'       => false,
        ];
    }
    return $out;
}

/** A stack's icon_url: [ok | missing | empty | broken, what it says (null: no file)] */
function clStackIconStatus(string $dir): array
{
    $file = "$dir/icon_url";
    if (!is_file($file)) {
        return ['missing', null];
    }
    $value = trim((string) @file_get_contents($file, false, null, 0, 1 << 20));
    if ($value === '') {
        return ['empty', ''];
    }
    return [clStackIconOk($value) ? 'ok' : 'broken', $value];
}

/**
 * Does Compose Manager show this icon_url (StackInfo::getIconUrl(), IconCache.php)?
 * An http(s) address, a data:image address, or a file under /mnt or its projects
 * folder — that file there (unknown while its disk sleeps: never woken for it)
 */
function clStackIconOk(string $v): bool
{
    if (str_starts_with($v, 'http://') || str_starts_with($v, 'https://')) {
        return filter_var($v, FILTER_VALIDATE_URL) !== false;
    }
    if (str_starts_with($v, 'data:')) {
        return preg_match('/^data:image\/[a-z0-9.+-]+(?:;[a-z0-9.+-]+=[^;,]+)*(?:;base64)?,.+$/i', $v) === 1;
    }
    if (!str_starts_with($v, '/') || str_contains($v, '..') || !(str_starts_with($v, '/mnt/') || str_starts_with($v, CL_COMPOSE_DEF . '/'))) {
        return false;
    }
    $there = clExists($v);
    return $there === null || ($there && is_file($v) && (int) @filesize($v) > 0);
}

/** May a picture be copied into this stack's folder for icon_url — a place Compose Manager shows files from? */
function clStackIconCopyOk(string $dir): bool
{
    return !str_contains($dir, '..') && preg_match('/[\x00-\x1f\x7f]/', $dir) !== 1
        && (str_starts_with($dir, CL_COMPOSE_DEF . '/') || (str_starts_with($dir, '/mnt/') && clSafe($dir)));
}

/**
 * The picture a stack's container shows, for the stack: its address, or (when
 * it may be copied into the stack's folder) its file on this server or Unraid's
 * copy of it — null when none of these
 */
function clStackIconFrom(array $c, bool $copy): ?string
{
    $v = (string) $c['value'];
    if (preg_match('#^https?://#i', $v) && clIconUrlOk($v) && clStackIconOk($v)) {
        return $v;
    }
    if (!$copy) {
        return null;
    }
    return clIconLocal($v) ?? clIconLocal(CL_DM_RAM . '/' . $c['name'] . '-icon.png');
}

/** Every template Unraid reads, in the order it searches them (DockerTemplates::getTemplates('all')): file, Name, Repository, Icon */
function clIconTemplates(): array
{
    $out = [];
    foreach ([CL_TEMPLATES, CL_TEMPLATES_USB] as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                                RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $path => $f) {
                if (!$f->isFile() || $f->getExtension() !== 'xml' || str_starts_with($f->getFilename(), '.')) {
                    continue;
                }
                $xml = (string) @file_get_contents($path, false, null, 0, 1 << 20);
                $field = fn (string $tag): string => preg_match('#<' . $tag . '>([^<]*)</' . $tag . '>#', $xml, $m)
                    ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1)) : '';
                $out[] = ['path' => (string) $path, 'key' => $f->getBasename('.xml'), 'name' => $field('Name'),
                          'repo' => $field('Repository'), 'icon' => $field('Icon')];
                if (count($out) >= 5000) {
                    break 2;
                }
            }
        } catch (Throwable) {
            // unreadable: as far as we got
        }
    }
    usort($out, fn ($a, $b) => strnatcasecmp($a['key'], $b['key']));
    return $out;
}

/** DockerUtil::ensureImageTag(): how Unraid compares a template's <Repository> with a container's image */
function clImageTag(string $image): string
{
    if (str_starts_with($image, 'sha256:')) {
        return trim(substr($image, 7, 12)) . ':latest';
    }
    if (!str_contains($image, '/')) {
        return clImageTag('library/' . $image);
    }
    $repo = $image;
    $tag = '';
    if (preg_match('@^(.+/)*([^/:]+)(:[^:/]*)*$@', $image, $m) && count($m) >= 3) {
        $repo = ($m[1] ?? '') . $m[2];
        $tag = str_replace(':', '', $m[3] ?? '');
    }
    $tag = trim($tag);
    return trim($repo) . ':' . (empty($tag) ? 'latest' : $tag);
}

/**
 * An image's name to look it up by: [exact, loose] — lower case, without tag and
 * digest, without docker.io and library/; loose also without any registry
 * (ghcr.io/versity/versitygw and versity/versitygw are the same app)
 */
function clIconRepo(string $image): array
{
    $i = strtolower(trim(preg_replace('/@sha256:[0-9a-f]*$/i', '', $image)));
    $i = preg_replace(['#:[^:/]*$#', '#^(docker\.io|index\.docker\.io|registry-1\.docker\.io)/#', '#^library/#'], '', $i);
    $parts = explode('/', $i);
    $loose = count($parts) > 1 && preg_match('/[.:]|^localhost$/', $parts[0]) ? implode('/', array_slice($parts, 1)) : $i;
    return [$i, preg_replace('#^library/#', '', $loose)];
}

/** The logo the table knows for an image (by its loose name), or null */
function clIconTableSlug(string $loose): ?string
{
    foreach (CL_ICON_TABLE as $re => $slug) {
        if (preg_match($re, $loose)) {
            return $slug;
        }
    }
    return null;
}

/** Names the collection might have the logo under, guessed from the image's last part — only offered once they load */
function clIconGuesses(string $loose): array
{
    $last = basename($loose);
    $slug = fn (string $s): string => trim(preg_replace(['/_+/', '/[^a-z0-9-]+/', '/-+/'], ['-', '', '-'], strtolower($s)), '-');
    $short = $last;
    for ($i = 0; $i < 2; $i++) {
        $short = preg_replace('/[-_.](server|app|docker|oss|ce|ee|aio|web|ui|official|community|stable)$/i', '', $short);
    }
    $out = [$slug($last), $slug(preg_replace('/^(docker|arch|unraid)[-_.]/i', '', $short)), $slug(preg_split('/[-_.]/', $last)[0])];
    return array_values(array_unique(array_filter($out, fn ($x) => strlen($x) >= 3 && !in_array($x, CL_ICON_GENERIC, true))));
}

/** A picture on this server named by its path — Unraid's downloader only opens it as file:// — or null */
function clIconLocal(string $value): ?string
{
    $path = str_starts_with($value, 'file://') ? substr($value, 7) : $value;
    if (!preg_match('#^/(boot|mnt|usr/local/emhttp)/[^\s"\'<>]+$#', $path) || str_contains($path, '/../') || !clSafe($path)) {
        return null;
    }
    return is_file($path) && (int) @filesize($path) <= CL_ICON_MAX && clIsPicture($path, true) ? "file://$path" : null;
}

/** Does a file start like a picture a browser shows (PNG, JPEG, GIF, WebP)? $png: only PNG */
function clIsPicture(string $file, bool $png = false): bool
{
    $h = @fopen($file, 'rb');
    if (!$h) {
        return false;
    }
    $head = (string) fread($h, 12);
    fclose($h);
    if (str_starts_with($head, "\x89PNG\r\n\x1a\n")) {
        return true;
    }
    return !$png && (str_starts_with($head, "\xFF\xD8\xFF") || str_starts_with($head, 'GIF8')
                     || (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP'));
}

/** The PNG pictures in Unraid's dockerMan/images folder (file names) */
function clIconFolder(string $dir = CL_DM_IMAGES): array
{
    $out = [];
    foreach (@scandir($dir) ?: [] as $f) {
        if (preg_match('/^[^.\/][^\/]*\.png$/i', $f) && count($out) < 1000) {
            $out[] = $f;
        }
    }
    return $out;
}

/**
 * Pictures in that folder named like the app: the file name holds the image's
 * name (AppleTimeMachine.png for mbentley/timemachine) or is its beginning
 * (emby.png for emby/embyserver), or holds the container's whole name — never
 * just the first word of the container's name (nextcloud.png is not
 * nextcloud-db's picture)
 */
function clIconFolderMatches(string $loose, string $name, array $files): array
{
    $norm = fn (string $s): string => (string) preg_replace('/[^a-z0-9]+/', '', strtolower($s));
    $keys = array_values(array_unique(array_filter(array_map($norm, clIconGuesses($loose)), fn ($k) => strlen($k) >= 3)));
    $own = $norm($name);
    $out = [];
    foreach ($files as $f) {
        $n = $norm(preg_replace('/\.png$/i', '', $f));
        if (strlen($n) < 3 || in_array($n, CL_ICON_GENERIC, true)) {
            continue;
        }
        $hit = strlen($own) >= 3 && ($n === $own || (strlen($own) >= 4 && str_contains($n, $own)));
        foreach ($keys as $k) {
            $hit = $hit || $n === $k || (strlen($k) >= 4 && str_contains($n, $k)) || (strlen($n) >= 4 && str_starts_with($k, $n));
        }
        if ($hit) {
            $out[] = $f;
        }
    }
    return $out;
}

/** A container's name as a file name in the office's icons folder */
function clIconFileName(string $name): string
{
    $s = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', $name), '._-');
    return substr($s !== '' ? $s : 'container', 0, 100);
}

/** Pictures uploaded for a container before that are still in the office's icons folder: <name>.png, <name>-2.png … */
function clIconUploads(string $name, string $dir = CL_ICON_DIR): array
{
    $re = '/^' . preg_quote(clIconFileName($name), '/') . '(-\d{1,2})?\.png$/';
    $out = [];
    foreach (@scandir($dir) ?: [] as $f) {
        if (preg_match($re, $f) && is_file("$dir/$f") && (int) @filesize("$dir/$f") <= CL_ICON_MAX && clIsPicture("$dir/$f", true)) {
            $out[] = "$dir/$f";
        }
    }
    return $out;
}

/** What kind of picture some bytes are, for a data: address (only PNG and JPEG), or null */
function clPictureType(string $bytes): ?string
{
    return match (true) {
        str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'image/png',
        str_starts_with($bytes, "\xFF\xD8\xFF")      => 'image/jpeg',
        default                                      => null,
    };
}

/**
 * A picture on this server as a data: address, so the page can show it (the
 * browser can't open a file on the server). Only for pictures I found myself
 * (the candidates), a PNG or JPEG of at most CL_ICON_MAX; kept while the file
 * is unchanged.
 */
function clIconPreview(string $path): ?string
{
    $st = is_file($path) ? @stat($path) : false;
    if (!$st || $st['size'] > CL_ICON_MAX) {
        return null;
    }
    $sig = "{$st['mtime']}:{$st['size']}";
    $cache = $GLOBALS['clPreviews'][$path] ?? null;
    if (($cache['sig'] ?? null) === $sig) {
        return $cache['data'];
    }
    $bytes = @file_get_contents($path, false, null, 0, CL_ICON_MAX + 1);
    $type = is_string($bytes) && strlen($bytes) <= CL_ICON_MAX ? clPictureType($bytes) : null;
    $data = $type !== null ? "data:$type;base64," . base64_encode($bytes) : null;
    $GLOBALS['clPreviews'][$path] = ['sig' => $sig, 'data' => $data];
    return $data;
}

/** The previews of the room's pictures on this server: file:// address => data: address (null: none, too big for the room) */
function clIconPreviews(array $list, int $budget = CL_PREVIEW_BUDGET): array
{
    $out = [];
    foreach ($list as $e) {
        // a stack's picture on this server is shown as it is (a container's through Unraid's copy)
        $mine = (string) ($e['shown'] ?? '');
        $own = $e['category'] === 'ok' && str_starts_with($mine, 'file://') && clSafe(substr($mine, 7)) ? [['url' => $mine]] : [];
        foreach ($e['category'] === 'ok' ? $own : $e['candidates'] as $c) {
            $url = $c['url'];
            if (!str_starts_with($url, 'file://') || array_key_exists($url, $out)) {
                continue;
            }
            $data = clIconPreview(substr($url, 7));
            $out[$url] = $data !== null && strlen($data) <= $budget ? $data : null;
            $budget -= strlen((string) $out[$url]);
        }
    }
    return $out;
}

/**
 * Community Applications' app feed on this server (in RAM once its Apps page was
 * opened): image => the pictures its apps use, with how many use each. Read with
 * grep (the feed is ~30 MB), only again when the feed changes.
 */
function clCaIcons(): array
{
    $st = @stat(CL_CA_TEMPLATES);
    if (!$st) {
        return ['at' => null, 'exact' => [], 'loose' => []];
    }
    $sig = $st['mtime'] . ':' . $st['size'];
    if (($GLOBALS['clCa']['sig'] ?? null) !== $sig) {
        [$exit, $text] = run(['grep', '-oE', CL_CA_PATTERN, CL_CA_TEMPLATES], 30);
        $GLOBALS['clCa'] = clCaParse($exit <= 1 ? $text : '') + ['sig' => $sig, 'at' => (int) $st['mtime']];
    }
    return $GLOBALS['clCa'];
}

/**
 * The feed's Repository and Icon fields in order (PHP-serialized, or JSON when CA
 * writes it readable): an Icon belongs to the Repository before it, as long as no
 * other entry (Name) began in between. Only http(s) pictures that may be PNGs.
 */
function clCaParse(string $text): array
{
    $exact = [];
    $loose = [];
    $repo = null;
    foreach (explode("\n", $text) as $line) {
        if (!preg_match('/^(?:s:\d+:"(Name|Repository|Icon)";(?:s:\d+:"([^"]*)")?|"(Name|Repository|Icon)": *"([^"]*)")$/', $line, $m)) {
            continue;
        }
        $key = $m[1] !== '' ? $m[1] : $m[3];
        $value = $m[1] !== '' ? ($m[2] ?? '') : str_replace('\/', '/', $m[4] ?? '');
        if ($key === 'Name') {
            $repo = null;
        } elseif ($key === 'Repository') {
            $repo = $value;
        } elseif ($repo !== null) {
            if (preg_match('#^https?://[^\s"\'<>\\\\]+$#i', $value) && !preg_match('#\.(svg|jpe?g|gif|webp|ico|bmp)(\?.*)?$#i', $value)) {
                [$e, $l] = clIconRepo($repo);
                $exact[$e][$value] = ($exact[$e][$value] ?? 0) + 1;
                $loose[$l][$value] = ($loose[$l][$value] ?? 0) + 1;
            }
            $repo = null;
        }
    }
    return ['exact' => $exact, 'loose' => $loose];
}

/**
 * Where a compose container's icon label goes: the override file Compose
 * Manager uses for the stack (OverrideInfo::resolveOverride(): <compose
 * file>.override.<ext>, or the old docker-compose.override.yml, in the stack's
 * folder). @return array{0: ?string, 1: ?string} the file, or why not
 */
function clIconOverride(array $s, ?string $service): array
{
    if ($service === null || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $service)) {
        return [null, 'no_service'];
    }
    if (!$s['reachable']) {
        return [null, 'asleep'];
    }
    if (!$s['file']) {
        return [null, 'no_service'];
    }
    if (strtolower(clMeta($s['dir'], 'labels_view_mode')) === 'advanced') {
        return [null, 'manual'];                   // "Override File Management: Manual" — the user's own file
    }
    $names = array_values(array_unique([clOverrideName($s['file']), 'docker-compose.override.yml']));
    if ($s['indirect'] !== null) {
        foreach ($names as $n) {
            if (is_file($s['src'] . "/$n")) {
                return [null, 'indirect_override'];  // Compose Manager takes that one, next to the compose file
            }
        }
    }
    // a service the compose file doesn't have would break the stack's next Compose Up
    $text = (string) @file_get_contents($s['file'], false, null, 0, 1 << 20);
    if (!preg_match('/^[ ]{2,8}["\']?' . preg_quote($service, '/') . '["\']?[ ]*:/m', $text)) {
        return [null, 'no_service'];
    }
    foreach ($names as $n) {
        if (is_file($s['dir'] . "/$n")) {
            return [$s['dir'] . "/$n", null];
        }
    }
    return [$s['dir'] . '/' . $names[0], null];    // none yet: made the way Compose Manager makes it
}

/** compose.yaml → compose.override.yaml (Compose Manager's OverrideInfo::buildComputedNameForPath()) */
function clOverrideName(string $composeFile): string
{
    $base = basename($composeFile);
    $name = preg_replace('/(\.[^.]+)$/', '.override$1', $base);
    return is_string($name) && $name !== '' && $name !== $base ? $name : "$base.override";
}

/** What Compose Manager writes into a new stack's override file (OverrideInfo::buildTemplateContent()) */
function clOverrideTemplate(): string
{
    return "# Override file for UI labels (icon, webui, shell)\n"
         . "# This file is managed by Compose Manager\n"
         . "#\n"
         . "# Manual example:\n"
         . "# services:\n"
         . "#   my-service:\n"
         . "#     labels:\n"
         . "#       net.unraid.docker.icon: https://icon-url\n"
         . "#       net.unraid.docker.webui: https://service-url\n"
         . "#       net.unraid.docker.shell: /bin/bash\n"
         . "services: {}\n";
}

/**
 * Fetches pictures the way Unraid's downloader will (no User-Agent, redirects
 * followed), at most CL_ICON_MAX each, into $dir/<n>.png — one curl, four at a time
 */
function clIconFetchCommand(array $urls, string $dir): array
{
    $cmd = ['curl', '-sS', '-g', '-L', '--max-redirs', '3', '--proto', '=http,https', '--proto-redir', '=http,https', '-A', '',
            '--max-filesize', (string) CL_ICON_MAX, '--connect-timeout', '5', '-m', '15', '--create-dirs', '--parallel', '--parallel-max', '4',
            '-w', "%{urlnum}\t%{http_code}\t%{size_download}\t%{content_type}\n"];
    foreach (array_values($urls) as $i => $url) {
        array_push($cmd, '-o', "$dir/$i.png", '--url', $url);
    }
    return $cmd;
}

/** curl's lines from clIconFetchCommand(): url => [ok, why, file] — a picture only when it answered 200 with a PNG */
function clIconFetchResults(string $out, array $urls, string $dir): array
{
    $urls = array_values($urls);
    $res = [];
    foreach (explode("\n", $out) as $line) {
        $f = explode("\t", $line);
        if (count($f) < 3 || !ctype_digit($f[0]) || !isset($urls[(int) $f[0]])) {
            continue;
        }
        $file = "$dir/{$f[0]}.png";
        $code = (int) $f[1];
        $why = match (true) {
            $code === 0                                       => 'unreachable',
            $code !== 200                                     => "http_$code",
            (int) @filesize($file) > CL_ICON_MAX               => 'too_big',
            !clIsPicture($file, true)                         => 'not_png',
            default                                           => null,
        };
        $res[$urls[(int) $f[0]]] = ['ok' => $why === null, 'why' => $why, 'file' => $why === null ? $file : null];
    }
    foreach ($urls as $url) {
        $res[$url] ??= ['ok' => false, 'why' => 'unreachable', 'file' => null];
    }
    return $res;
}

/** The fetched pictures' folder in RAM, gone again */
function clIconTidy(string $dir): void
{
    if (str_starts_with($dir, officeTmpDir() . '/cleanup-icons')) {
        array_map('unlink', glob("$dir/*.png") ?: []);
        @rmdir($dir);
    }
}

/**
 * Checks in the background whether the pictures found can be loaded (each again after a while; at a tour the ones that
 * didn't) — addresses only: a file on this server was checked when it was found (clIconLocal()), curl won't open it
 */
function clIconQueue(array $icons, bool $again): void
{
    $checked = clCache()['icons'] ?? [];
    $now = time();
    $urls = [];
    foreach ($icons as $e) {
        foreach ($e['candidates'] as $c) {
            $r = $checked[$c['url']] ?? null;
            if (!str_starts_with($c['url'], 'file://') && ($r === null || $now - (int) $r['at'] > ($r['ok'] ? CL_ICON_OK_TTL : ($again ? 0 : CL_ICON_BAD_TTL)))) {
                $urls[$c['url']] = true;
            }
        }
    }
    if ($urls) {
        $urls = array_slice(array_keys($urls), 0, CL_ICON_BATCH);     // the rest right after (clJobDone())
        if (officeTmpEnsure() === null) {
            return;                                  // no private folder for the pictures: checked another time
        }
        $dir = officeTmpDir() . '/cleanup-icons-check';     // never the RAM folder on /run (lib/rundir.php)
        clJobAdd('icons', 'icons', [clIconFetchCommand($urls, $dir)], 120, true, ['urls' => $urls, 'dir' => $dir]);
    }
}

/** The room as the page shows it: each picture found with whether it loads, the first one that does as the suggestion */
function clIconState(array $list, array $cache, callable $pending): array
{
    $checked = $cache['icons'] ?? [];
    foreach ($list as &$e) {
        $candidates = [];
        foreach ($e['candidates'] as $c) {
            $r = str_starts_with($c['url'], 'file://') ? ['ok' => true] : ($checked[$c['url']] ?? null);
            $status = $r === null ? 'pending' : ($r['ok'] ? 'ok' : 'bad');
            if ($status !== 'bad') {
                $candidates[] = $c + ['status' => $status];
            }
        }
        $e['candidates'] = $candidates;
        $ok = array_values(array_filter($candidates, fn ($c) => $c['status'] === 'ok'));
        $e['suggest'] = $ok[0]['url'] ?? null;
        $e['checking'] = count($ok) < count($candidates);
    }
    unset($e);
    return ['list' => $list, 'loop' => cleanupIconLoopRisk($list), 'checking' => $pending('icons'),
            'ca_at' => @filemtime(CL_CA_TEMPLATES) ?: null, 'collection' => 'homarr-labs/dashboard-icons',
            'previews' => clIconPreviews($list), 'upload_dir' => CL_ICON_DIR];
}

/**
 * Unraid 7.3.2's Docker page and Dashboard show question.png for a container
 * without a picture — a file 7.3.2 doesn't ship — and their onerror loads it
 * again forever (~1000 requests/s, /var/log full in minutes). Tied to the
 * versions known to do it, so it goes quiet once Unraid fixes it. Also for
 * the caretaker; $list: the room's containers (else from docker.json).
 */
function cleanupIconLoopRisk(?array $list = null): array
{
    $version = preg_match('/^version="?([^"\s]+)"?/m', (string) @file_get_contents('/etc/unraid-version'), $m) ? $m[1] : '';
    $affected = in_array($version, CL_LOOP_VERSIONS, true);
    $missing = $affected && !is_file(CL_DM_FALLBACK);
    $n = 0;
    if ($affected) {
        $list ??= $GLOBALS['clState']['icons']['list'] ?? null;
        if (is_array($list)) {
            $n = count(array_filter($list, fn ($e) => $e['category'] !== 'ok' && ($e['target'] ?? 'container') === 'container'));
        } else {
            $names = houseContainers();
            foreach (readJson(CL_DM_JSON) ?? [] as $name => $info) {
                $n += isset($names[$name]) && in_array($info['icon'] ?? '', ['', CL_DM_FALLBACK_WEB], true) ? 1 : 0;
            }
        }
    }
    return ['version' => $version, 'affected' => $affected, 'fallback_missing' => $missing, 'containers' => $n,
            'risk' => $missing && $n > 0, 'standin' => clIconStandIn() !== null];
}

/** A picture Unraid or one of its plugins ships, to stand in for the missing question.png */
function clIconStandIn(): ?string
{
    foreach (CL_STANDINS as $f) {
        if (is_file($f) && clIsPicture($f, true)) {
            return $f;
        }
    }
    return null;
}

// --------------------------------------------------------------------- VMs

/** The VMs libvirt knows (its XML files), only while the VM service runs — without it nothing about VMs can be told */
function clVmFacts(): array
{
    $enabled = (readCfg('/boot/config/domain.cfg')['SERVICE'] ?? 'disable') === 'enable';
    $mounted = false;
    foreach (mountTable() as $m) {
        $mounted = $mounted || $m['mount'] === CL_LIBVIRT;
    }
    $out = ['enabled' => $enabled, 'ok' => $enabled && $mounted && is_dir(CL_LIBVIRT . '/qemu'), 'vms' => []];
    $states = [];
    if ($out['ok'] && bin('virsh')) {
        [$exit, $list] = run(['virsh', 'list', '--all'], 20);
        foreach ($exit === 0 ? explode("\n", $list) : [] as $line) {
            if (preg_match('/^\s*(\d+|-)\s+(.+?)\s{2,}(\S.*?)\s*$/', $line, $m)) {
                $states[$m[2]] = $m[3];
            }
        }
    }
    foreach ($out['ok'] ? (glob(CL_LIBVIRT . '/qemu/*.xml') ?: []) : [] as $f) {
        $xml = (string) @file_get_contents($f, false, null, 0, 1 << 20);
        // its disk and CD files: <disk type='file' device='disk|cdrom'> … <source file='…'/>
        $files = [];
        preg_match_all('#<disk\b[^>]*\btype=[\'"]file[\'"][^>]*\bdevice=[\'"](disk|cdrom)[\'"][^>]*>(.*?)</disk>#s', $xml, $dm, PREG_SET_ORDER);
        foreach ($dm as $d) {
            if (preg_match('#<source\b[^>]*\bfile=[\'"]([^\'"]+)[\'"]#', $d[2], $src)) {
                $files[] = ['device' => $d[1], 'path' => html_entity_decode($src[1], ENT_QUOTES | ENT_XML1)];
            }
        }
        $name = preg_match('#<name>([^<]+)</name>#', $xml, $m) ? html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_XML1) : basename($f, '.xml');
        $out['vms'][$name] = [
            'name'  => $name,
            'uuid'  => preg_match('#<uuid>\s*(' . CL_UUID . ')\s*</uuid>#i', $xml, $m) ? strtolower($m[1]) : null,
            'nvram' => preg_match('#<nvram[^>]*>([^<]+)</nvram>#', $xml, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1)) : null,
            'mnt'   => clMntPaths(html_entity_decode($xml, ENT_QUOTES | ENT_XML1)),
            'files' => $files,
            'state' => $states[$name] ?? null,
        ];
    }
    return $out;
}

/**
 * What deleted VMs left in libvirt.img: NVRAM files and TPM states of a UUID
 * no VM has, snapshot lists of a name no VM has. NVRAM copies of an existing
 * VM's snapshots belong to its snapshots (Ms. Snapshotini), not here.
 */
function clLibvirtOrphans(array $vms): array
{
    if (!$vms['ok']) {
        return [];
    }
    $uuids = [];
    $nvrams = [];
    foreach ($vms['vms'] as $v) {
        if ($v['uuid']) {
            $uuids[$v['uuid']] = true;
        }
        if ($v['nvram']) {
            $nvrams[$v['nvram']] = true;
        }
    }
    $out = [];
    foreach (glob(CL_LIBVIRT . '/qemu/nvram/*') ?: [] as $f) {
        if (is_file($f) && !isset($nvrams[$f]) && preg_match('/^(' . CL_UUID . ')(S\d{14})?_VARS/i', basename($f), $m) && !isset($uuids[strtolower($m[1])])) {
            $out[] = ['kind' => 'nvram', 'name' => basename($f), 'path' => $f, 'uuid' => strtolower($m[1]), 'snapshot' => !empty($m[2]),
                      'bytes' => (int) @filesize($f), 'mtime' => (int) @filemtime($f)];
        }
    }
    foreach (glob(CL_LIBVIRT . '/qemu/swtpm/tpm-states/*', GLOB_ONLYDIR) ?: [] as $d) {
        if (preg_match('/^' . CL_UUID . '$/i', basename($d)) && !isset($uuids[strtolower(basename($d))]) && !is_link($d)) {
            $out[] = ['kind' => 'tpm', 'name' => basename($d), 'path' => $d, 'uuid' => strtolower(basename($d)), 'snapshot' => false,
                      'bytes' => clDirBytes($d), 'mtime' => clNewest($d)];
        }
    }
    $zfs = false;                       // listed once, only when a list of the ZFS method asks for it
    foreach (glob(clSnapshotDbDir() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        if (!isset($vms['vms'][basename($d)]) && !is_link($d)) {
            $out[] = ['kind' => 'snapshotdb', 'name' => basename($d), 'path' => $d, 'uuid' => null, 'snapshot' => false,
                      'bytes' => clDirBytes($d), 'mtime' => clNewest($d)] + clSnapshotDbJudge($d, $zfs);
        }
    }
    return $out;
}

/** Unraid's VM snapshot lists (tests: Ms. Snapshotini's $GLOBALS['snapshotVm']['db']) */
function clSnapshotDbDir(): string
{
    return function_exists('snapshotVmDb') ? snapshotVmDb() : CL_LIBVIRT . '/qemu/snapshotdb';
}

/**
 * A snapshot list without its VM, judged as Ms. Snapshotini does (issue #3, snapshotVmJudge()): put away only when
 * nothing of any entry is left on disk. Something left (a ZFS snapshot, an overlay, a memory dump): `vm_left` with what;
 * can't tell (a method she doesn't know, a sleeping disk, no dataset, a list that can't be read): `vm_unsure`. Sleeping
 * disks are never looked at (her tour's view of what sleeps). $zfs: false until ZFS was listed (null: it can't be).
 */
function clSnapshotDbJudge(string $dir, array|false|null &$zfs): array
{
    $none = ['entries' => 0, 'names' => [], 'left' => [], 'unsure' => [], 'vm_why' => null];
    if (!function_exists('snapshotVmJudge')) {
        return ['unsure' => [['why' => 'no_path', 'what' => '']], 'vm_why' => 'vm_unsure'] + $none;
    }
    $db = "$dir/snapshots.db";
    if (!file_exists($db) && !is_link($db)) {
        return $none;                   // no list at all: it names nothing
    }
    $entries = is_link($db) ? null : json_decode((string) @file_get_contents($db), true);
    if (!is_array($entries)) {
        return ['unsure' => [['why' => 'unreadable', 'what' => $db]], 'vm_why' => 'vm_unsure'] + $none;
    }
    if ($zfs === false && snapshotVmNeedsZfs($entries)) {
        try {
            $zfs = snapshotReadZfs(null, false);
        } catch (Throwable $e) {
            $zfs = null;
        }
    }
    $j = snapshotVmJudge($entries, $zfs ?: null, $GLOBALS['clCtx']['asleep'] ?? null);
    return ['entries' => count($j['names']), 'names' => $j['names'], 'left' => $j['left'], 'unsure' => $j['unsure'],
            'vm_why' => $j['left'] ? 'vm_left' : ($j['unsure'] ? 'vm_unsure' : null)];
}

/** Newest change in a small folder */
function clNewest(string $dir): int
{
    $t = (int) @filemtime($dir);
    foreach (glob("$dir/*") ?: [] as $f) {
        $t = max($t, (int) @filemtime($f));
    }
    return $t;
}

/** Disk images at the first level of the isos share (other files there are the user's business) */
function clMediaFiles(array $isos): array
{
    $files = [];
    foreach ($isos['places'] as $root => $place) {
        foreach (@scandir($place['path']) ?: [] as $name) {
            $full = $place['path'] . "/$name";
            if ($name[0] === '.' || !preg_match(CL_MEDIA, $name) || is_link($full) || !is_file($full)) {
                continue;
            }
            $st = @stat($full);
            $files[$name]['name'] = $name;
            $files[$name]['parts'][] = ['root' => $root, 'path' => $full, 'dataset' => null, 'file' => true,
                                        'mtime' => (int) ($st['mtime'] ?? 0), 'bytes' => (int) ($st['blocks'] ?? 0) * 512];
        }
    }
    uksort($files, 'strnatcasecmp');
    return array_values($files);
}

// --------------------------------------------------------------------- appdata

/** Where a share lives (from Unraid's setting, e.g. /mnt/user/appdata/): one path per pool or awake array disk that holds it */
function clSharePlaces(string $path, array $roots, array $asleep): array
{
    $share = preg_match('#^/mnt/[^/]+/([^/]+)#', $path, $m) ? $m[1] : basename(rtrim($path, '/'));
    $array = (clShareCfg($share)['shareUseCache'] ?? 'no') !== 'only';
    $places = [];
    $sleeping = [];
    $skipped = [];
    // «leave these places out» (skipplaces.php): the share on the list — not looked for at all; a left-out pool or the
    // array — not looked into, never asleep for her (nothing to wake there), named in `skipped`
    $whole = officeShareSkipped($share);
    foreach ($whole ? [] : $roots as $name => $r) {
        if ($r['kind'] === 'disk' && !$array) {
            continue;
        }
        if (officeRootSkipped((string) $name)) {
            $skipped[] = $r['kind'] === 'disk' ? 'array' : (string) $name;
            continue;
        }
        if (clPoolAsleep($name, $asleep)) {
            $sleeping[] = $name;
            continue;
        }
        if (is_dir("/mnt/$name/$share")) {
            $places[$name] = ['root' => $name, 'path' => "/mnt/$name/$share", 'fs' => $r['fs']];
        }
    }
    return ['share' => $share, 'setting' => rtrim($path, '/'), 'places' => $places, 'asleep' => $sleeping,
            'skipped' => $whole ? 'share' : ($skipped ? array_values(array_unique($skipped)) : null)];
}

/**
 * A dataset can go into the trash with zfs rename when it sits right under the
 * share's own dataset and its mountpoint is inherited (so it moves along)
 */
function clZfsMovable(string $ds, ?string $parent): bool
{
    if (!isset($GLOBALS['clFresh']['zfs'])) {
        $GLOBALS['clFresh']['zfs'] = [];
        [$exit, $out] = run(['zfs', 'get', '-H', '-o', 'name,source', '-t', 'filesystem', 'mountpoint'], 30);
        foreach ($exit === 0 ? rows($out) : [] as $f) {
            $GLOBALS['clFresh']['zfs'][$f[0]] = $f[1] ?? '';
        }
    }
    $sources = $GLOBALS['clFresh']['zfs'];
    return $parent !== null && dirname($ds) === $parent && preg_match('/^(inherited|default)/', $sources[$ds] ?? 'local') === 1;
}

/**
 * The datasets the rooms show (folders of appdata and domains that are datasets of their own, Mr. Restori's leftovers,
 * the storeroom's parked datasets) — all on awake pools: their places were looked at only there
 *
 * @return list<string>
 */
function clRawDatasets(array $raw): array
{
    $names = [];
    foreach (['appdata', 'domains'] as $share) {
        foreach ($raw[$share]['folders']['list'] ?? [] as $f) {
            foreach ($f['parts'] as $p) {
                $names[] = $p['dataset'];
            }
        }
    }
    foreach ($raw['leftovers']['list'] ?? [] as $e) {
        foreach ($e['parts'] as $p) {
            $names[] = $p['dataset'];
        }
    }
    foreach ($raw['trash'] ?? [] as $run) {
        foreach ($run['items'] as $it) {
            $names[] = $it['present'] && empty($it['asleep']) ? $it['zfs'] : null;      // a sleeping pool is never asked
        }
    }
    // a dataset under its pool (a share's folder is never a pool's root; a tmpfs mount's source is no dataset)
    return array_values(array_unique(array_filter($names, fn ($n) => is_string($n) && str_contains($n, '/') && clZfsNameOk($n))));
}

/**
 * What putting a dataset away or removing it concerns: ZFS's `used` (its files, its snapshots and the datasets inside
 * it) and how much of that its snapshots hold. find (the folders' measurement) sees only the live files — a dataset
 * set aside whose content lies in its snapshots (used 17 GB, referenced 0) showed «0 B». One zfs call per tour, only
 * the datasets named (never a sleeping pool's: see clRawDatasets()).
 *
 * @param list<string> $names
 * @return array<string, array{used:int, snaps:int}>
 */
function clZfsSpace(array $names, ?callable $zfs = null): array
{
    if (!$names || (!$zfs && !bin('zfs'))) {
        return [];
    }
    $zfs ??= fn (array $cmd): array => run($cmd, 30);
    $out = [];
    foreach (array_chunk($names, 200) as $chunk) {
        // a dataset gone meanwhile: zfs says so on stderr and still lists the others
        [, $text] = $zfs(array_merge(['zfs', 'list', '-Hp', '-o', 'name,used,usedbysnapshots'], $chunk));
        foreach (rows((string) $text) as $f) {
            if (count($f) >= 3 && in_array($f[0], $chunk, true) && ctype_digit($f[1]) && ctype_digit($f[2])) {
                $out[$f[0]] = ['used' => (int) $f[1], 'snaps' => (int) $f[2]];
            }
        }
    }
    return $out;
}

/**
 * What one of Mr. Restori's journals names belongs to his room only («Mr. Restori's leftovers»): left out of her other
 * rooms (appdata, domains, isos) — matched exactly by path (the path his journal names, through /mnt/user or a pool,
 * and each part she found of it), never by a name's pattern. $folders: ['list' => [{name, parts: [{path …}]}], …].
 */
function clWithoutLeftovers(array $folders, array $leftovers, string $share): array
{
    $paths = [];
    foreach ($leftovers as $e) {
        $paths[$e['path']] = true;
        foreach ($e['parts'] as $p) {
            $paths[$p['path']] = true;
        }
    }
    if (!$paths) {
        return $folders;
    }
    $list = [];
    foreach ($folders['list'] as $f) {
        if (isset($paths["/mnt/user/$share/{$f['name']}"]) || isset($paths["/mnt/user0/$share/{$f['name']}"])) {
            continue;
        }
        $f['parts'] = array_values(array_filter($f['parts'], fn ($p) => !isset($paths[$p['path']])));
        if ($f['parts']) {
            $list[] = $f;
        }
    }
    $folders['list'] = $list;
    return $folders;
}

/** First-level folders of a share, over all places it lives on */
function clShareFolders(array $share): array
{
    $mounts = [];
    foreach (mountTable() as $m) {
        $mounts[$m['mount']] = $m['source'];
    }
    $folders = [];
    $files = 0;
    foreach ($share['places'] as $root => $place) {
        foreach (@scandir($place['path']) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name[0] === '.' || storeroomName($name) || $name === CL_LEGACY || str_starts_with($name, '_quarantaene-')) {
                continue;
            }
            $full = $place['path'] . "/$name";
            if (is_link($full) || !is_dir($full)) {
                $files++;
                continue;
            }
            if (count($folders) >= CL_FOLDER_LIMIT && !isset($folders[$name])) {
                continue;
            }
            $ds = $mounts[$full] ?? null;               // its own filesystem: rename(2) can't move it, zfs rename can
            $folders[$name]['name'] = $name;
            $folders[$name]['parts'][] = [
                'root'    => $root,
                'path'    => $full,
                'dataset' => $ds,
                'zfs'     => $ds !== null && clZfsMovable($ds, $mounts[$place['path']] ?? null),
                'mtime'   => (int) @filemtime($full),
            ];
        }
    }
    uksort($folders, 'strnatcasecmp');
    return ['list' => array_values($folders), 'files' => $files];
}

// --------------------------------------------------------------------- Mr. Restori's leftovers

/**
 * Mr. Restori's journals, newest first (at most CL_RESTORE_MAX): only from his own folder (a real folder of
 * root's that nobody else may write in) and only his own files (plain, root's) — she renames the paths in
 * them, so a journal anybody could have written would lead her anywhere. Read again only when changed.
 *
 * @return list<array> the journals (each carries its id)
 */
function clRestoreJournals(?string $dir = null): array
{
    $dir ??= $GLOBALS['clRestoreDir'] ?? DATA_DIR . '/restore';
    $own = function (string $p, int $type): ?array {
        $st = @lstat($p);
        return $st && ($st['mode'] & 0170000) === $type && $st['uid'] === 0 && !($st['mode'] & 0022) ? $st : null;
    };
    clearstatcache();
    if (!$own($dir, 0040000)) {
        return [];
    }
    $ids = array_slice(array_values(array_filter(@scandir($dir, SCANDIR_SORT_DESCENDING) ?: [], fn ($n) => (bool) preg_match(CL_RESTORE_ID, $n))), 0, CL_RESTORE_MAX);
    $cache = $GLOBALS['clJournals'] ?? [];        // id => [stamp of the file, journal]
    $out = [];
    foreach ($ids as $id) {
        $st = $own("$dir/$id", 0040000) ? $own("$dir/$id/journal.json", 0100000) : null;
        if (!$st) {
            continue;
        }
        $key = $st['mtime'] . ':' . $st['size'] . ':' . $st['ino'];
        if (($cache[$id][0] ?? null) !== $key) {
            $j = readJson("$dir/$id/journal.json");
            $cache[$id] = [$key, is_array($j) && ($j['id'] ?? null) === $id ? $j : null];
        }
        if ($cache[$id][1] !== null) {
            $out[] = $cache[$id][1];
        }
    }
    $GLOBALS['clJournals'] = array_intersect_key($cache, array_flip($ids));
    return $out;
}

/** Could Mr. Restori's «Put back» still undo this restore (his rsCanPutback(), in short)? Then what he put aside is his way back */
function clRestoreUndoable(array $j): bool
{
    if (in_array($j['kind'] ?? '', ['putback', 'kopia'], true)
        || !in_array($j['result'] ?? '', ['ok', 'warnings', 'failed', 'interrupted', 'running', 'queued'], true)) {
        return false;
    }
    return !(is_array($j['putback'] ?? null) && ($j['putback']['result'] ?? '') !== 'refused');
}

/**
 * What one restore left, from its journal — only paths of exactly the shapes he writes, with this restore's own
 * time: what a step put aside (<name>.aside-<time>, .putback-<time>, <file>.restored-aside-<time>, the time's
 * folder of his on the flash or in libvirt.img), a copy next to the live one (<name>.restored-<time>; after a
 * swap it is the live one, gone from there) and the folder of the safety dumps. Never a guess by name. A pull from
 * a partner names its new dataset by name (its `pull` step, and `pulled` once it landed: <pool>/…/<name>.restored-<time>):
 * its path is that name (what = pulled, clPulledPlace() looks where it is — scenario batch G, BG2: she took only /mnt/
 * paths and never listed one).
 *
 * @return list<array{path: string, dataset: ?string, what: string, back: bool}>  back: his «Put back» needs it
 */
function clLeftoverUnits(array $j): array
{
    if (!preg_match(CL_RESTORE_ID, (string) ($j['id'] ?? ''), $m)) {
        return [];
    }
    $stamp = $m[1];
    $undoable = clRestoreUndoable($j);
    $units = [];
    $add = function (string $path, ?string $ds, string $what, bool $back) use (&$units): void {
        if (clTrashPathOk($path) && !isset($units[$path])) {
            $units[$path] = ['path' => $path, 'dataset' => $ds, 'what' => $what, 'back' => $back];
        }
    };
    $dataset = fn (mixed $ds, string $path): ?string => is_string($ds) && clZfsNameOk($ds) && basename($ds) === basename($path) ? $ds : null;
    foreach ((array) ($j['aside'] ?? []) as $a) {
        $to = is_array($a) && is_string($a['to'] ?? null) && !str_contains($a['to'], '{') ? $a['to'] : '';
        if ($to === '') {
            continue;
        }
        if (($a['what'] ?? '') === 'safety_dump') {
            if (preg_match(CL_SAFETY_DUMPS, dirname($to), $x) && $x[1] === $stamp) {
                $add(dirname($to), null, 'safety', $undoable);       // «Put back» plays the dump back
            }
            continue;
        }
        foreach (['flash' => CL_FLASH, 'libvirt' => CL_LIBVIRT] as $what => $base) {
            foreach ([CL_RESTORE_ASIDE, CL_RESTORE_ASIDE_OLD] as $aside) {        // a journal from before issue #7 names the old folder
                if (str_starts_with($to, "$base/$aside/$stamp/")) {
                    $add(officeHiddenNow("$base/$aside/$stamp"), null, $what, $undoable);       // where it lies now (moved over)
                    continue 3;
                }
            }
        }
        if (str_starts_with($to, '/mnt/') && preg_match(CL_LEFTOVER_NAME, $to, $x) && $x[2] === $stamp && $x[1] !== 'restored') {
            $what = ['aside' => 'aside', 'putback' => 'putback', 'restored-aside' => 'file_aside'][$x[1]];
            $add($to, $dataset($a['to_dataset'] ?? null, $to), $what, $undoable && $what !== 'putback');
        }
    }
    // a pull from a partner: the dataset its step made (also one cut short: a token of zfs recv -s) and what landed
    $pulls = array_merge(array_map(fn ($st) => is_array($st) && ($st['do'] ?? '') === 'pull' ? ($st['dataset'] ?? null) : null, (array) ($j['steps'] ?? [])),
                         array_map(fn ($p) => is_array($p) ? ($p['dataset'] ?? null) : null, (array) ($j['pulled'] ?? [])));
    foreach ($pulls as $ds) {
        if (is_string($ds) && clZfsNameOk($ds) && str_contains($ds, '/') && preg_match(CL_LEFTOVER_NAME, $ds, $x) && $x[1] === 'restored' && $x[2] === $stamp
            && !isset($units[$ds])) {
            $units[$ds] = ['path' => $ds, 'dataset' => $ds, 'what' => 'pulled', 'back' => false];
        }
    }
    foreach ((array) ($j['steps'] ?? []) as $st) {
        $to = is_array($st) && ($st['do'] ?? '') === 'copy' && is_string($st['to'] ?? null) ? $st['to'] : '';
        if (str_starts_with($to, '/mnt/') && preg_match(CL_LEFTOVER_NAME, $to, $x) && $x[1] === 'restored' && $x[2] === $stamp) {
            $add($to, $dataset($st['dataset'] ?? null, $to), 'restored', false);
        }
    }
    return array_values($units);
}

/**
 * Where a dataset Mr. Restori pulled from a partner is now: on a sleeping pool not looked at (named instead — never
 * woken here); else its mount (the kernel's table) or, not mounted, zfs's word that it is still there. Never a part
 * that can go into her storeroom: why «pulled» (his «Remove what was pulled…» destroys exactly it).
 *
 * @param array<string, array> $mounts mount point => mountTable() entry
 */
function clPulledPlace(array $u, array $mounts, ?callable $zfs = null): array
{
    $ds = (string) $u['dataset'];
    $pool = explode('/', $ds)[0];
    $out = ['parts' => [], 'asleep' => [], 'why' => 'pulled', 'trash' => [], 'known' => true];
    if (clPoolAsleep($pool, $GLOBALS['clCtx']['asleep'] ?? [])) {
        return ['asleep' => [$pool], 'why' => 'asleep'] + $out;
    }
    $at = null;
    foreach ($mounts as $mp => $m) {
        if (($m['fs'] ?? '') === 'zfs' && ($m['source'] ?? '') === $ds) {
            $at = (string) $mp;
            break;
        }
    }
    if ($at === null && !isset(clZfsSpace([$ds], $zfs)[$ds])) {
        return $out;                                  // gone: removed by his «Remove what was pulled…»
    }
    $out['parts'][] = ['root' => $pool, 'path' => $at ?? $ds, 'dataset' => $ds, 'trash' => '', 'file' => false, 'bytes' => null];
    return $out;
}

/** Is this one of the places Mr. Restori leaves things (the shapes clLeftoverUnits() takes)? For putting one back */
function clLeftoverShape(string $path): bool
{
    return clTrashPathOk($path) && (preg_match('#^(?:' . preg_quote(CL_FLASH, '#') . '|' . preg_quote(CL_LIBVIRT, '#') . ')/(?:'
            . preg_quote(CL_RESTORE_ASIDE, '#') . '|' . preg_quote(CL_RESTORE_ASIDE_OLD, '#') . ')/\d{8}-\d{6}$#D', $path)
        || preg_match(CL_SAFETY_DUMPS, $path) || (str_starts_with($path, '/mnt/') && preg_match(CL_LEFTOVER_NAME, $path)));
}

/** The pools and array disks that may hold a share: [awake ones that have its folder, sleeping ones that might] */
function clShareRootsOf(string $share): array
{
    $ctx = $GLOBALS['clCtx'];
    $cfg = clShareCfg($share);
    $use = $cfg['shareUseCache'] ?? 'no';
    $pools = $use === 'no' ? [] : array_filter([$cfg['shareCachePool'] ?? '', $cfg['shareCachePool2'] ?? '']);
    $array = $use === 'no' || ($use !== 'only' && ($cfg['shareCachePool2'] ?? '') === '');
    $awake = $asleep = [];
    foreach ($ctx['roots'] as $name => $r) {
        $name = (string) $name;
        if (clPoolAsleep($name, $ctx['asleep'])) {
            if ($r['kind'] === 'disk' ? $array : in_array($name, $pools, true)) {
                $asleep[] = $name;
            }
        } elseif (is_dir("/mnt/$name/$share")) {
            $awake[] = $name;
        }
    }
    return [$awake, $asleep];
}

/**
 * Her storeroom for something at $path: inside its share, on the very filesystem of the folder it lies in —
 * the share's top on that pool or disk, or a dataset of its own inside the share; never above the share (a
 * folder at a disk's top would be a share of its own). Null when its folder isn't there.
 */
function clLeftoverTrash(string $path, string $shareTop): ?string
{
    $dir = dirname($path);
    $dev = @stat($dir)['dev'] ?? null;
    if ($dev === null || !under($dir, $shareTop)) {
        return null;
    }
    while ($dir !== $shareTop && (@stat(dirname($dir))['dev'] ?? null) === $dev) {
        $dir = dirname($dir);
    }
    return "$dir/" . CL_TRASH;
}

/**
 * Where a leftover is now — its parts, each on its own pool or disk (through /mnt/user it may lie on several) —
 * looked at cheaply: never on a sleeping disk (they are named instead), libvirt.img only while mounted. Also the
 * storerooms such a thing goes into, so her runs there are found again after it was put away.
 *
 * @param array<string, array> $mounts mount point => mountTable() entry
 * @return array{parts: list<array>, asleep: list<string>, why: ?string, trash: list<string>, known: bool}
 */
function clLeftoverPlace(array $u, bool $libvirt, array $mounts): array
{
    $path = $u['path'];
    $out = ['parts' => [], 'asleep' => [], 'why' => null, 'trash' => [], 'known' => true];
    $part = function (string $root, string $p, ?string $ds, string $trash): array {
        $file = is_link($p) || !is_dir($p);
        return ['root' => $root, 'path' => $p, 'dataset' => $ds, 'trash' => $trash, 'file' => $file,
                'bytes' => $file ? (is_link($p) ? 0 : (int) (@stat($p)['blocks'] ?? 0) * 512) : null];
    };
    foreach (['flash' => CL_FLASH, 'libvirt' => CL_LIBVIRT] as $where => $base) {
        if (!str_starts_with($path, "$base/")) {
            continue;
        }
        if ($where === 'libvirt' && !$libvirt) {
            return ['why' => 'vm_off'] + $out;        // libvirt.img isn't mounted: can't look
        }
        $out['trash'][] = "$base/" . CL_TRASH;
        if (file_exists($path) || is_link($path)) {
            $out['parts'][] = $part($where, $path, null, "$base/" . CL_TRASH);
        }
        return $out;
    }
    $ctx = $GLOBALS['clCtx'];
    if (!preg_match('#^/mnt/([^/]+)/([^/]+)/(.+)$#', $path, $m)) {
        return ['known' => false] + $out;
    }
    if ($m[1] === 'user' || $m[1] === 'user0') {
        [$awake, $out['asleep']] = clShareRootsOf($m[2]);
    } elseif (isset($ctx['roots'][$m[1]])) {
        [$awake, $out['asleep']] = clPoolAsleep($m[1], $ctx['asleep']) ? [[], [$m[1]]] : [[$m[1]], []];
    } else {
        return ['known' => false] + $out;
    }
    foreach ($awake as $root) {
        $top = "/mnt/$root/{$m[2]}";
        $p = "$top/{$m[3]}";
        $trash = clLeftoverTrash($p, $top);
        if ($trash === null) {
            continue;                                 // its folder isn't on this pool or disk
        }
        $out['trash'][] = $trash;
        if (!file_exists($p) && !is_link($p)) {
            continue;
        }
        $ds = null;
        if (isset($mounts[$p])) {
            // a filesystem of its own: only a ZFS dataset named like it moves, with zfs rename next to the storeroom
            $ds = $mounts[$p]['fs'] === 'zfs' ? $mounts[$p]['source'] : null;
            if ($ds === null || basename($ds) !== basename($p) || !clZfsMovable($ds, dirname($ds))) {
                $out['why'] ??= 'dataset';
            }
        } elseif (!is_link($p) && (@stat($p)['dev'] ?? null) !== (@stat(dirname($trash))['dev'] ?? null)) {
            $out['why'] ??= 'own_fs';
        }
        $out['parts'][] = $part($root, $p, $ds, $trash);
    }
    if ($out['asleep']) {
        $out['why'] ??= 'asleep';
    }
    return $out;
}

/**
 * Mr. Restori's leftovers, newest restore first: every one his journals name that is still there (or can't be
 * looked at — asleep, libvirt.img not mounted), with its parts. 'restores': how many journals; 'trash': the
 * storerooms such things go into; 'asleep': the sleeping disks she didn't look at.
 */
function clLeftovers(bool $libvirt): array
{
    $mounts = [];
    foreach (mountTable() as $m) {
        $mounts[$m['mount']] = $m;
    }
    $journals = clRestoreJournals();
    $out = ['restores' => count($journals), 'list' => [], 'trash' => [], 'asleep' => []];
    $seen = [];
    foreach ($journals as $j) {
        $restore = ['id' => (string) $j['id'], 'kind' => (string) ($j['kind'] ?? ''), 'what' => (string) ($j['what'] ?? ''),
                    'time' => (int) ($j['created'] ?? 0), 'result' => (string) ($j['result'] ?? ''),
                    'undone' => is_array($j['putback'] ?? null) && in_array($j['putback']['result'] ?? '', ['ok', 'warnings'], true)];
        foreach (clLeftoverUnits($j) as $u) {
            if (isset($seen[$u['path']])) {
                continue;
            }
            $seen[$u['path']] = true;
            $at = $u['what'] === 'pulled' ? clPulledPlace($u, $mounts) : clLeftoverPlace($u, $libvirt, $mounts);
            foreach ($at['trash'] as $t) {
                $out['trash'][$t] = true;
            }
            if (!$at['known'] || (!$at['parts'] && !$at['asleep'] && $at['why'] !== 'vm_off')) {
                continue;                             // gone: put back, put away or removed
            }
            $out['asleep'] = array_merge($out['asleep'], $at['asleep']);
            $there = $at['parts'] ? true : null;
            $out['list'][] = [
                'id'       => 'leftover:' . substr(sha1($u['path']), 0, 20),
                'kind'     => 'leftover',
                'what'     => $u['what'],
                'name'     => basename($u['path']),
                'path'     => $u['path'],
                'restore'  => $restore,
                'time'     => clStampTime(substr($restore['id'], 0, 15), $u['path']),
                'parts'    => $at['parts'],
                'asleep'   => $at['asleep'],
                'exists'   => $there,
                'category' => $there === null ? 'unknown' : ($u['what'] === 'pulled' ? 'pulled' : ($u['back'] ? 'way_back' : 'leftover')),
                'why'      => $at['why'],
                'force'    => $u['back'],
                'used_by'  => [],
                'notes'    => [],
            ];
        }
    }
    $out['trash'] = array_keys($out['trash']);
    $out['asleep'] = array_values(array_unique($out['asleep']));
    return $out;
}

/**
 * Mr. Restori's leftovers with their sizes: a dataset as ZFS counts it with its snapshots (clZfsSpace() — a VM's folder
 * he set aside may hold everything in them: «0 B» by find), anything else as measured in the background (files at
 * once). 'snaps': how much of 'bytes' the snapshots hold.
 */
function clLeftoverSizes(array $list, array $cache, callable $pending, array $space): array
{
    $out = [];
    foreach ($list as $e) {
        $bytes = 0;
        $snaps = 0;
        $e['measuring'] = false;
        foreach ($e['parts'] as &$p) {
            $ds = $p['dataset'] !== null ? ($space[$p['dataset']] ?? null) : null;
            $p['snaps'] = $ds ? $ds['snaps'] : null;
            if ($ds) {
                $p['bytes'] = $ds['used'];
                $snaps += $ds['snaps'];
            } elseif (!$p['file']) {
                $size = $cache['sizes'][$p['path']] ?? null;
                $p['bytes'] = $size && empty($size['error']) ? $size['bytes'] : null;
                $e['measuring'] = $e['measuring'] || $pending('measure:' . $p['path']);
            }
            $bytes = $bytes === null || $p['bytes'] === null ? null : $bytes + $p['bytes'];
        }
        unset($p);
        $e['bytes'] = $e['parts'] ? $bytes : null;
        $e['snaps'] = $e['parts'] ? $snaps : null;
        $out[] = $e;
    }
    return $out;
}

/** Back from the storeroom: only to where Mr. Restori leaves things, on the storeroom's own filesystem */
function clLeftoverHome(string $from, string $runRoot): string
{
    $base = dirname($runRoot);
    return clLeftoverShape($from) && under($from, $base) && $from !== $base ? dirname($from) : '';
}

/**
 * Back from the storeroom: one of Mr. Backupsy's packages (his let-go, agent/desks/backup-letgo.php) only into a backup
 * place's folder — `<…>/backup|unraid-backup/apps|vms/<name>`, `…/server`, `…/flash` — on the storeroom's own filesystem
 */
function clPackageHome(string $from, string $runRoot): string
{
    $base = dirname($runRoot);
    return clTrashPathOk($from) && under($from, $base) && $from !== $base
        && preg_match('#/(?:backup|unraid-backup)/(?:(?:apps|vms)/[^/]+|server|flash)$#D', $from) ? dirname($from) : '';
}

// ===================================================================== build

/** Everything the page shows, from the last tour plus what the background work found */
function clBuild(): array
{
    $raw = $GLOBALS['clRaw'] ?? null;
    if (!$raw) {
        return $GLOBALS['clState'] ?? [];
    }
    $cache = clCache();
    $jobs = $GLOBALS['clJobs'];
    $pending = fn (string $key): bool => isset($jobs['running'][$key]) || isset($jobs['queue'][$key]);
    $docker = $raw['docker'];
    $vmf = $raw['vms'];
    $flash = $cache['flash'] ?? null;
    $searched = $flash !== null && !$pending('flash');
    $refs = clRefList($raw, $flash);

    // names that suggest a folder belongs to something, even when nothing mounts it
    $named = [];
    foreach ($docker['containers'] as $c) {
        $named[strtolower($c['name'])] ??= ['kind' => 'container', 'name' => $c['name']];
    }
    foreach ($raw['templates'] as $t) {
        if ($t['name'] !== '') {
            $named[strtolower($t['name'])] ??= ['kind' => 'template', 'name' => $t['file']];
        }
    }
    foreach ($raw['stacks']['list'] as $s) {
        $named[strtolower($s['folder'])] ??= ['kind' => 'stack', 'name' => $s['folder']];
        $named[strtolower($s['project'])] ??= ['kind' => 'stack', 'name' => $s['folder']];
    }
    $vmNamed = [];
    foreach ($vmf['vms'] as $v) {
        $vmNamed[strtolower($v['name'])] = ['kind' => 'vm', 'name' => $v['name']];
    }

    $ad = $raw['appdata'];
    [$adRefs, $mounters] = clTopRefs($refs, $ad['share']);
    $complete = $searched && $docker['ok'];
    $space = $raw['zfs_space'] ?? [];
    $folders = clKeep(clFolderEntries($ad['folders']['list'], $adRefs, $named, 'appdata', $docker['ok'], $complete, $cache, $pending, $space),
                      clKeepNames($ad['share'], $ad['folders']['list']));

    // VMs: what deleted VMs left behind (a stopped Docker can't name these, unless it is switched off anyway)
    $vmItems = [];
    $vmComplete = $searched && $vmf['ok'] && ($docker['ok'] || !$docker['enabled']);
    if ($vmf['enabled']) {
        // VMs that are still set up, but whose disk files are gone: removed in Unraid (that takes NVRAM and TPM along)
        foreach ($vmf['vms'] as $v) {
            $disks = [];
            foreach ($v['files'] as $file) {
                $disks[] = $file + ['exists' => clExists($file['path'])];
            }
            $missing = array_filter($disks, fn ($d) => $d['device'] === 'disk' && $d['exists'] === false);
            if ($missing) {
                $vmItems[] = ['id' => 'vmdef:' . $v['name'], 'kind' => 'vmdef', 'name' => $v['name'], 'category' => 'broken',
                              'state' => $v['state'], 'uuid' => $v['uuid'], 'disks' => $disks,
                              'missing' => count($missing), 'total' => count(array_filter($disks, fn ($d) => $d['device'] === 'disk')),
                              'bytes' => null, 'used_by' => [], 'notes' => [], 'why' => 'in_unraid', 'force' => false];
            }
        }
        foreach ($raw['libvirt'] as $o) {
            // a VM's snapshot list only when nothing of it is left on disk (vm_left / vm_unsure: shown, nothing offered)
            $why = $vmf['ok'] ? ($o['vm_why'] ?? null) : 'vm_off';
            unset($o['vm_why']);
            $vmItems[] = $o + ['id' => "{$o['kind']}:{$o['name']}", 'category' => 'orphan', 'used_by' => [], 'notes' => [],
                               'why' => $why, 'force' => false];
        }
        [$domRefs] = clTopRefs($refs, $raw['domains']['share']);
        $vmItems = array_merge($vmItems, clKeep(clFolderEntries($raw['domains']['folders']['list'], $domRefs, $vmNamed, 'domain', $vmf['ok'], $vmComplete, $cache, $pending, $space),
                                                clKeepNames($raw['domains']['share'], $raw['domains']['folders']['list'])));
        [$isoRefs] = clTopRefs($refs, $raw['isos']['share']);
        foreach (clFolderEntries($raw['isos']['files'], $isoRefs, [], 'iso', $vmf['ok'], $vmComplete, $cache, $pending) as $e) {
            $e['category'] = in_array($e['category'], ['unused', 'check'], true) ? 'media' : $e['category'];
            $vmItems[] = $e;
        }
    }

    $templates = array_map(function (array $t) use ($docker): array {
        unset($t['mnt']);
        $t['kind'] = 'template';
        $t['why'] = !$docker['ok'] ? 'docker_down' : null;
        $t['force'] = $t['category'] === 'in_use';
        return $t;
    }, $raw['templates']);

    $stacks = array_map(function (array $s) use ($docker): array {
        unset($s['sig']);
        $s['kind'] = 'stack';
        $s['why'] = !$docker['ok'] ? 'docker_down' : (!$s['reachable'] ? 'asleep'
                  : ($s['containers'] && (!$s['file'] || !$docker['compose']) ? 'no_compose' : null));
        $s['force'] = $s['category'] === 'in_use';
        return $s;
    }, $raw['stacks']['list']);

    $runs = [];
    $trashBytes = 0;
    foreach ($raw['trash'] as $run) {
        $size = $cache['sizes'][$run['path']] ?? null;
        $run['bytes'] = is_file($run['path']) ? (int) @filesize($run['path']) : ($size && empty($size['error']) ? $size['bytes'] : null);
        $run['measuring'] = $pending('measure:' . $run['path']);
        $run['snaps'] = 0;
        foreach ($run['items'] as $it) {             // parked datasets lie next to the run folder
            $ds = $it['zfs'] !== null && $it['present'] ? ($space[$it['zfs']] ?? null) : null;
            if ($ds) {                               // with their snapshots: emptying destroys them too
                $run['bytes'] = $run['bytes'] === null ? null : $run['bytes'] + $ds['used'];
                $run['snaps'] += $ds['snaps'];
            } elseif ($it['zfs_path'] && $run['bytes'] !== null) {
                $ds = $cache['sizes'][$it['zfs_path']] ?? null;
                $run['bytes'] = $ds && empty($ds['error']) ? $run['bytes'] + $ds['bytes'] : null;
                $run['measuring'] = $run['measuring'] || $pending('measure:' . $it['zfs_path']);
            }
        }
        $trashBytes = $trashBytes === null || ($run['bytes'] === null && !$run['purging']) ? null : $trashBytes + (int) $run['bytes'];
        $runs[] = $run;
    }
    usort($runs, fn ($a, $b) => $b['time'] <=> $a['time']);

    // Mr. Restori's leftovers: sizes as measured in the background (files at once, datasets by ZFS) — one in a place the
    // user left out is shown, never offered (skipplaces.php)
    $leftovers = array_map(fn (array $e) => clSkippedEntry($e), clLeftoverSizes($raw['leftovers']['list'] ?? [], $cache, $pending, $space));

    $keys = array_keys($jobs['running'] + $jobs['queue']);
    $state = [
        'time'      => time(),
        'duration_ms' => $GLOBALS['clState']['duration_ms'] ?? 0,
        'host'      => hostname(),
        'docker'    => [
            'ok'         => $docker['ok'],
            'enabled'    => $docker['enabled'],
            'silent'     => $docker['silent'] ?? false,      // switched on, no answer in time (B15): her tick looks again once it answers
            'compose'    => $docker['compose'],
            'containers' => count($docker['containers']),
            'cache_at'   => clBuildKnown($cache)['at'] ?? null,
            'build'      => clBuildState($cache),
            'list'       => array_merge(clDrillEntries($raw['drill'] ?? []), clDockerEntries($raw, $cache, $pending)),
        ],
        'backup_running' => ($holder = backupLockHolder()) !== null,
        'busy_what' => clBusyWhat($holder),                    // … and what it is, for her words
        'schedule'  => clSchedule(),                           // her tour on schedule: the cron line, the last one (Office.scheduleTile)
        'restore_running' => ($holder['holder'] ?? '') === 'restore',   // Mr. Restori is bringing something back
        'looked'    => $raw['at'] ?? null,                   // her last look at the server (time: this state's, also after a measurement)
        'restore_newer' => clRestoreNewer($raw['at'] ?? null, clBackupBusy()),     // a restore finished since: the page looks again
        'templates' => ['dir' => CL_TEMPLATES, 'list' => array_merge($templates, $raw['strays']),
                        'strays_at' => $cache['strays']['at'] ?? null, 'strays_searching' => $pending('strays:flash') || $pending('strays:pools'),
                        'strays_skipped' => $cache['strays']['skipped'] ?? 0, 'strays_skipped_dirs' => $cache['strays']['skipped_dirs'] ?? [],
                        'strays_partial' => !empty($cache['strays']['partial'])],
        'stacks'    => ['root' => $raw['stacks']['root'], 'exists' => $raw['stacks']['exists'], 'list' => $stacks],
        'scripts'   => $raw['scripts'] + ['dir' => CL_US_SCRIPTS],
        'flash'     => $raw['flash'] ?? ['dir' => clShareCfgDir(), 'known' => false, 'list' => []],
        'snaponly'  => $raw['snaponly'] ?? null,           // her checks read it from here (snap_only, snap_kept)
        'appdata'   => [
            'share'    => $ad['share'],
            'places'   => array_values($ad['places']),
            'asleep'   => $ad['asleep'],
            'skipped'  => $ad['skipped'] ?? null,         // 'share', the left-out places it lies on, or null (skipplaces.php)
            'mounters' => $mounters,
            'complete' => $complete,
            'flash_at' => $flash['at'] ?? null,
            'flash_partial' => $searched && !($flash['ok'] ?? true),      // stopped at its limit or its time: «unused» is only «check»
            'flash_bulky' => count((array) ($flash['bulky'] ?? [])),       // logs and long lists on the flash: what they name only «mentioned»
            'list'     => $folders,
        ],
        'vms'       => [
            'enabled'  => $vmf['enabled'],
            'ok'       => $vmf['ok'],
            'count'    => count($vmf['vms']),
            'domains'  => ['share' => $raw['domains']['share'], 'places' => array_values($raw['domains']['places']), 'asleep' => $raw['domains']['asleep'],
                           'skipped' => $raw['domains']['skipped'] ?? null],
            'isos'     => ['share' => $raw['isos']['share'], 'places' => array_values($raw['isos']['places']), 'asleep' => $raw['isos']['asleep'],
                           'skipped' => $raw['isos']['skipped'] ?? null],
            'complete' => $vmComplete,
            'flash_partial' => $searched && !($flash['ok'] ?? true),
            'list'     => $vmItems,
        ],
        'leftovers' => ['restores' => (int) ($raw['leftovers']['restores'] ?? 0), 'asleep' => $raw['leftovers']['asleep'] ?? [], 'list' => $leftovers],
        'partners'  => ['asleep' => $raw['partners']['asleep'] ?? [], 'list' => array_map(fn (array $e) => clSkippedEntry($e), $raw['partners']['list'] ?? [])],
        'trash'     => ['runs' => $runs, 'bytes' => $trashBytes, 'asleep' => array_values((array) ($raw['trash_asleep'] ?? []))],
        'icons'     => clIconState($raw['icons'] ?? [], $cache, $pending),
        'jobs'      => [
            'busy'      => count($keys) + (isset($GLOBALS['clPruneOrphan']) ? 1 : 0),
            'flash'     => $pending('flash'),
            'measuring' => count(array_filter($keys, fn ($k) => str_starts_with($k, 'measure:'))),
            'purging'   => count(array_filter($keys, fn ($k) => str_starts_with($k, 'purge:'))),
            'docker'    => count(array_filter($keys, fn ($k) => $k === 'prune:cache' || str_starts_with($k, 'df:'))) + (isset($GLOBALS['clPruneOrphan']) ? 1 : 0),
        ],
    ];
    $GLOBALS['clState'] = $state;
    return $state;
}

/**
 * An entry of hers that lies in a place the user left out (skipplaces.php: its path, a part's, its pool): shown with
 * `why` «skipped» — never offered, never put away (clParkCheck()); a reason she already had stays first.
 */
function clSkippedEntry(array $e, ?array $list = null): array
{
    if ($e['why'] !== null) {
        return $e;
    }
    $paths = array_merge([(string) ($e['path'] ?? '')], array_map(fn ($p) => (string) ($p['path'] ?? ''), $e['parts'] ?? []),
                         isset($e['pool']) ? ['/mnt/' . $e['pool']] : []);
    foreach ($paths as $path) {
        if ($path !== '' && officeSkipWhy($path, $list) !== null) {
            return ['why' => 'skipped'] + $e;
        }
    }
    return $e;
}

/**
 * The stray search on the pools (three levels deep): the shares the user left out pruned on every pool it walks —
 * find's -path, its pattern characters escaped (a share's name is the user's). @return list<string> «-o -path X» pairs
 */
function clStrayPrune(array $pools, array $shares): array
{
    $out = [];
    foreach ($pools as $pool) {
        foreach ($shares as $share) {
            array_push($out, '-o', '-path', $pool . '/' . addcslashes((string) $share, '\\*?['));
        }
    }
    return $out;
}

/** Every path something names: [path, kind, name, weak] — containers, templates, stacks, compose files, VMs, the flash */
function clRefList(array $raw, ?array $flash): array
{
    $refs = [];
    foreach ($raw['docker']['containers'] as $c) {
        foreach ($c['binds'] as $b) {
            $refs[] = [$b, 'container', $c['name'], false];
        }
    }
    foreach ($raw['templates'] as $t) {
        foreach ($t['mnt'] as $p) {
            $refs[] = [$p, 'template', $t['file'], false];
        }
    }
    $managed = [];
    foreach ($raw['stacks']['list'] as $s) {
        foreach (array_merge([$s['project']], $s['alts']) as $p) {
            $managed[$p] = true;
        }
        foreach (array_merge($s['paths'], array_filter([$s['src'], $s['file'], $s['env'], $s['indirect']])) as $p) {
            $refs[] = [$p, 'stack', $s['folder'], false];
        }
    }
    $refs[] = [$raw['stacks']['root'], 'stack', basename($raw['stacks']['root']), false];
    foreach ($raw['compose'] as $project => $files) {
        foreach (isset($managed[$project]) ? [] : $files as $paths) {
            foreach ($paths as $p) {
                $refs[] = [$p, 'compose', (string) $project, false];
            }
        }
    }
    foreach ($raw['vms']['vms'] as $v) {
        foreach ($v['mnt'] as $p) {
            $refs[] = [$p, 'vm', $v['name'], false];
        }
    }
    $bulky = array_flip((array) ($flash['bulky'] ?? []));
    foreach ($flash['lines'] ?? [] as [$file, $p]) {
        if (under($file, CL_TEMPLATES) || under($file, $raw['stacks']['root'])) {
            continue;                                  // counted above, with their names
        }
        $rel = substr($file, strlen(CL_FLASH) + 1);
        $refs[] = [$p, 'flash', $rel, (bool) preg_match(CL_WEAK, $rel) || isset($bulky[$file])];
    }
    return $refs;
}

/** Who names which first-level entry of a share; and the containers that mount the whole share (they say nothing) */
function clTopRefs(array $refs, string $share): array
{
    $roots = $GLOBALS['clCtx']['roots'];
    $tops = [];
    $mounters = [];
    foreach ($refs as [$path, $kind, $name, $weak]) {
        if (!preg_match('#^/mnt/([^/]+)/([^/]+)(?:/([^/]+))?#', rtrim($path, '/'), $m)
            || !($m[1] === 'user' || $m[1] === 'user0' || isset($roots[$m[1]])) || $m[2] !== $share) {
            continue;
        }
        $top = $m[3] ?? '';
        if ($top === '') {
            if ($kind === 'container') {
                $mounters[$name] = true;
            }
            continue;
        }
        if (storeroomName($top) || $top === CL_LEGACY || str_starts_with($top, '_quarantaene-')) {
            continue;
        }
        $tops[$top]["$kind:$name"] ??= ['kind' => $kind, 'name' => $name, 'weak' => $weak];
        $tops[$top]["$kind:$name"]['weak'] = $tops[$top]["$kind:$name"]['weak'] && $weak;
    }
    return [$tops, array_keys($mounters)];
}

/**
 * First-level entries of a share (appdata and domains folders, disk images in
 * isos) with who names them, how big they are and what they are:
 *   used     something names it
 *   check    nothing does, but it has the same name as something, is only
 *            mentioned in caches, or was changed in the last CL_FRESH_DAYS
 *   unused   nothing names it
 *   unknown  can't tell ($known false: Docker or the VM service doesn't answer)
 */
function clFolderEntries(array $list, array $tops, array $named, string $kind, bool $known, bool $complete, array $cache, callable $pending, array $space = []): array
{
    $now = time();
    $out = [];
    foreach ($list as $f) {
        $by = array_values($tops[$f['name']] ?? []);
        $strong = array_values(array_filter($by, fn ($r) => !$r['weak']));
        $parts = [];
        $m = ['bytes' => 0, 'files' => 0, 'newest' => 0, 'top' => [], 'at' => PHP_INT_MAX, 'measured' => true, 'measuring' => false, 'partial' => false, 'snaps' => 0];
        foreach ($f['parts'] as $p) {
            if (!empty($p['file'])) {
                $size = ['bytes' => $p['bytes'], 'files' => 1, 'newest' => $p['mtime'], 'top' => [], 'at' => $now];
                $busy = false;
            } else {
                $size = $cache['sizes'][$p['path']] ?? null;
                $busy = $pending('measure:' . $p['path']);
            }
            $ok = $size && empty($size['error']);
            $m['measured'] = $m['measured'] && $ok;
            $m['measuring'] = $m['measuring'] || $busy;
            $m['partial'] = $m['partial'] || !empty($size['partial']);
            // a dataset of its own: its size with its snapshots (find counts only the live files; its newest change still decides)
            $ds = !empty($p['dataset']) ? ($space[$p['dataset']] ?? null) : null;
            if ($ok && $ds) {
                $size['bytes'] = $ds['used'];
                $m['snaps'] += $ds['snaps'];
            }
            if ($ok) {
                $m['bytes'] += $size['bytes'];
                $m['files'] += $size['files'];
                $m['newest'] = max($m['newest'], $size['newest'] ?: $p['mtime']);
                $m['at'] = min($m['at'], $size['at']);
                foreach ($size['top'] as [$t, $rel]) {
                    $m['top'][] = [$t, count($f['parts']) > 1 ? $p['root'] . ": $rel" : $rel];
                }
            }
            $prot = backupProtectionInfo($p['path']);      // what is really there, and why it is less than set (backup_note)
            $parts[] = $p + ['bytes' => $ok ? $size['bytes'] : null, 'snaps' => $ok && $ds ? $ds['snaps'] : null, 'backup' => $prot['level'],
                             'backup_note' => backupProtectionNote($prot)];
        }
        usort($m['top'], fn ($a, $b) => $b[0] <=> $a[0]);
        $m['top'] = array_slice($m['top'], 0, 5);

        $notes = [];
        $same = $strong ? null : ($named[strtolower($f['name'])] ?? null);
        if ($same) {
            $notes[] = ['why' => 'same_name'] + $same;
        }
        if ($by && !$strong) {
            $notes[] = ['why' => 'weak', 'names' => array_column($by, 'name')];
        }
        if (!$strong && $m['measured'] && $m['newest'] > $now - CL_FRESH_DAYS * 86400) {
            $notes[] = ['why' => 'fresh', 'days' => intdiv($now - $m['newest'], 86400)];
        }
        $partial = !$strong && $complete && !(($cache['flash'] ?? [])['ok'] ?? true);
        if ($partial) {
            $notes[] = ['why' => 'flash_partial'];             // the rest of the flash may name it: never «unused»
        }
        $category = !$known ? 'unknown' : ($strong ? 'used' : ($notes ? 'check' : 'unused'));

        $why = null;
        if ($category === 'unknown') {
            $why = $kind === 'appdata' ? 'docker_down' : 'vm_off';
        } elseif (array_filter($f['parts'], fn ($p) => $p['dataset'] && !$p['zfs'])) {
            $why = 'dataset';
        } elseif (!$complete) {
            $why = 'checking';
        } elseif ($partial) {
            $why = 'flash_partial';             // not fully checked: offered on no ground the search couldn't see (put away refused)
        } elseif ($m['measuring']) {
            $why = 'measuring';
        } elseif ($category !== 'used' && (!$m['measured'] || $m['at'] < $now - CL_MEASURE_TTL)) {
            $why = 'measure_first';             // its newest change decides whether it is only "check"
        }
        $out[] = [
            'id'       => "$kind:" . $f['name'],
            'kind'     => $kind,
            'name'     => $f['name'],
            'category' => $category,
            'notes'    => $notes,
            'used_by'  => array_slice($by, 0, 25),
            'used_more' => max(0, count($by) - 25),
            'parts'    => $parts,
            'bytes'    => $m['measured'] ? $m['bytes'] : null,
            'snaps'    => $m['measured'] ? $m['snaps'] : null,     // of those bytes, what the snapshots of its datasets hold
            'files'    => $m['measured'] ? $m['files'] : null,
            'newest'   => $m['measured'] ? $m['newest'] : null,
            'top'      => $m['top'],
            'measured_at' => $m['measured'] ? $m['at'] : null,
            'measuring' => $m['measuring'],
            'partial'  => $m['partial'],
            'why'      => $why,
            'force'    => $category === 'used',
        ];
    }
    return $out;
}

// --------------------------------------------------------------------- what the office keeps in appdata and domains

/**
 * First-level entries of appdata or domains that are never hers to put away, whoever names them (2026-10-15): the
 * office's own (its data folder, anything named UnraidSecretaryOffice / unraid-secretary-office), Mr. Backupsy's backup
 * place in that share, and what a partner holds — a dataset under the partners' place, or the folder of an app or VM
 * Mr. Backupsy sends to a partner office (its copies there go on from this dataset's snapshots: renamed, the chain
 * breaks). name => office | backup_place | partner_held. $settings: the engine's settings.ini (tests pass their own);
 * the backup place where it is (backupPlaceShare(): settings.ini gone, where the last runs wrote — never a leftover then),
 * $ubData the engine's data folder for that (tests).
 *
 * @param list<array{name:string, parts:list<array>}> $folders
 * @return array<string, string>
 */
function clKeepNames(string $share, array $folders, ?array $settings = null, ?string $dataDir = null, ?string $ubData = null): array
{
    $settings ??= backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $dataDir ??= DATA_DIR_USER;
    $keep = [];
    $q = preg_quote($share, '#');
    if (preg_match("#^/mnt/[^/]+/$q/([^/]+)#", $dataDir, $m)) {
        $keep[$m[1]] = 'office';
    }
    if ($share !== '' && backupPlaceShare($settings, $ubData ?? BACKUP_DATA_DIR)['share'] === $share) {
        $keep[$share === BACKUP_OFFICE_SHARE ? BACKUP_DESK_DIR : 'unraid-backup'] = 'backup_place';
    }
    $sent = [];
    foreach ($settings as $section => $keys) {
        if (!is_array($keys) || !preg_match('/^(app|vm)\|(.+)$/D', (string) $section, $s) || !array_filter((array) ($keys['partner'] ?? []), 'is_string')) {
            continue;
        }
        foreach ((array) ($keys['folder'] ?? []) as $f) {
            if (is_string($f) && preg_match("#^$q/([^/]+)/?$#D", $f, $m)) {
                $sent[$m[1]] = true;
            }
        }
        if ($s[1] === 'vm') {
            $sent[$s[2]] = true;                          // a VM's folder in domains carries its name
        }
    }
    foreach ($folders as $f) {
        $n = $f['name'];
        if (isset($keep[$n])) {
            continue;
        }
        if (preg_match('/^(UnraidSecretaryOffice|unraid-secretary-office)/i', $n)) {
            $keep[$n] = 'office';
            continue;
        }
        foreach ($f['parts'] ?? [] as $p) {
            $ds = $p['dataset'] ?? null;
            if (is_string($ds) && (partnerLookDataset($ds) !== null || str_contains("/$ds/", '/' . PARTNER_PARENT . '/'))) {
                $keep[$n] = 'partner_held';
            }
        }
        if (!isset($keep[$n]) && isset($sent[$n])) {
            $keep[$n] = 'partner_held';
        }
    }
    return $keep;
}

/** Her folder entries with what the office keeps marked: `kept` says whose, `why` refuses it (no «anyway») */
function clKeep(array $entries, array $keep): array
{
    foreach ($entries as &$e) {
        $k = $keep[$e['name']] ?? null;
        $e['kept'] = $k;
        if ($k !== null && $e['why'] !== 'docker_down' && $e['why'] !== 'vm_off') {
            $e['why'] = $k;
        }
    }
    unset($e);
    return $entries;
}

// --------------------------------------------------------------------- a dataset's way into the storeroom

const CL_ZFS_SNAPS_MAX = 300;          // snapshots listed per dataset in the preview (the count is always whole)

/**
 * Whose a snapshot is, by its name: Ms. Snapshotini's plans (uso-plan-…), Mr. Backupsy's runs (the engine's prefix,
 * exactly <prefix>YYYYMMDD-HHMM), a partner's copy (the door's names, on a dataset under the partners' place) —
 * anybody else's is «manual» (taken by hand, or by a tool the office doesn't know).
 */
function clSnapOwner(string $snap, array $prefixes): string
{
    [$ds, $name] = array_pad(explode('@', $snap, 2), 2, '');
    return match (true) {
        str_starts_with($name, 'uso-plan-')                                     => 'plan',
        partnerLookDataset($ds) !== null && preg_match(PARTNER_SNAP_RE, $name) === 1 => 'partner',
        backupIsEngineSnap($name, $prefixes)                                    => 'backup',
        default                                                                 => 'manual',
    };
}

/**
 * What putting one entry's datasets away does — read only, the page's preview: per dataset the exact zfs rename (the
 * time in the new name is the moment of the click: `stamp`, from now), what it holds (used, of that the snapshots),
 * the datasets inside it that go along, and every snapshot (also theirs) with whose it is. One zfs list per dataset.
 *
 * @return list<array{dataset:string, path:string, to:string, used:?int, snaps_bytes:?int, inside:list<string>,
 *                    snapshots:list<array{name:string, used:int, time:int, owner:string}>, count:int, owners:array<string,int>}>
 */
function clZfsPlan(array $e, ?callable $zfs = null, ?array $prefixes = null, ?string $stamp = null): array
{
    $zfs ??= fn (array $cmd): array => run($cmd, 60);
    $prefixes ??= backupEngineSnapPrefixes();
    $stamp ??= date('Ymd-His');
    $out = [];
    foreach ($e['parts'] ?? [] as $p) {
        $ds = $p['dataset'] ?? null;
        if (!is_string($ds) || !clZfsNameOk($ds)) {
            continue;
        }
        $plan = ['dataset' => $ds, 'path' => (string) $p['path'], 'to' => dirname($ds) . '/' . CL_TRASH . "-$stamp-" . basename($ds),
                 'used' => null, 'snaps_bytes' => null, 'inside' => [], 'snapshots' => [], 'count' => 0,
                 'owners' => ['plan' => 0, 'backup' => 0, 'partner' => 0, 'manual' => 0]];
        [$exit, $text] = $zfs(['zfs', 'list', '-Hp', '-r', '-t', 'filesystem,volume,snapshot', '-o', 'name,used,usedbysnapshots,creation', '-s', 'creation', $ds]);
        foreach ($exit === 0 ? rows((string) $text) : [] as $f) {
            if (count($f) < 4 || !ctype_digit($f[1]) || ($f[0] !== $ds && !str_starts_with($f[0], "$ds/") && !str_starts_with($f[0], "$ds@"))) {
                continue;
            }
            if ($f[0] === $ds) {
                $plan['used'] = (int) $f[1];
                $plan['snaps_bytes'] = ctype_digit($f[2]) ? (int) $f[2] : null;
            } elseif (!str_contains($f[0], '@')) {
                $plan['inside'][] = $f[0];
            } else {
                $owner = clSnapOwner($f[0], $prefixes);
                $plan['owners'][$owner]++;
                $plan['count']++;
                if (count($plan['snapshots']) < CL_ZFS_SNAPS_MAX) {
                    $plan['snapshots'][] = ['name' => $f[0], 'used' => (int) $f[1], 'time' => ctype_digit($f[3]) ? (int) $f[3] : 0, 'owner' => $owner];
                }
            }
        }
        $out[] = $plan;
    }
    return $out;
}

/** The page's preview before datasets go into the storeroom: her look again, then each chosen entry's clZfsPlan() */
function clZfsPreview(array $ids): array
{
    $state = clScan(false, false);
    $all = clIndex($state);
    $plans = [];
    foreach ($ids as $id) {
        $e = $all[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
        if (in_array($e['kind'], CL_ZFS_CONFIRM, true) && array_filter($e['parts'] ?? [], fn ($p) => !empty($p['dataset']))) {
            $plans[] = ['id' => $id, 'datasets' => clZfsPlan($e, $GLOBALS['clZfsStub'] ?? null)];
        }
    }
    return ['ok' => true, 'plans' => $plans];
}

/** Docker's own leftovers: images no container uses (dangling or tagged), volumes no container mounts, the build cache */
function clDockerEntries(array $raw, array $cache, callable $pending): array
{
    $d = $raw['docker'];
    if (!$d['ok']) {
        return [];
    }
    $imageUsers = [];
    $volumeUsers = [];
    foreach ($d['containers'] as $c) {
        $imageUsers[$c['image_id']][] = $c['name'];
        foreach ($c['volumes'] as $v) {
            $volumeUsers[$v][] = $c['name'];
        }
    }
    // templates and stacks that name an image would need it again to be set up
    $namedBy = [];
    foreach ($raw['templates'] as $t) {
        if ($t['image'] !== '') {
            $namedBy[clNormImage($t['image'])]["template:{$t['file']}"] = ['kind' => 'template', 'name' => $t['file']];
        }
    }
    $stackOf = [];
    foreach ($raw['stacks']['list'] as $s) {
        foreach ($s['images'] as $i) {
            $namedBy[clNormImage($i['ref'])]["stack:{$s['folder']}"] = ['kind' => 'stack', 'name' => $s['folder']];
        }
        foreach (array_merge([$s['project']], $s['alts']) as $p) {
            $stackOf[$p] = $s['folder'];
        }
    }
    $users = fn (array $names) => array_map(fn ($n) => ['kind' => 'container', 'name' => $n, 'weak' => false], $names);

    $out = [];
    foreach ($d['by_id'] as $id => $img) {
        $by = $imageUsers[$id] ?? [];
        $names = [];
        foreach ($img['refs'] as $r) {
            $names += $namedBy[clNormImage($r)] ?? [];
        }
        $out[] = [
            'id' => "image:$id", 'kind' => 'image', 'image_id' => $id, 'refs' => $img['refs'],
            'name' => $img['refs'][0] ?? ($by ? $d['containers'][$by[0]]['image'] : substr(preg_replace('/^sha256:/', '', $id), 0, 12)),
            'category' => $by ? 'used' : ($img['refs'] ? 'unused' : 'dangling'),
            'bytes' => $img['bytes'], 'created' => $img['created'], 'path' => null, 'pull' => $img['pull'] ?? null,
            'used_by' => $users($by), 'notes' => $names ? [['why' => 'named_by', 'names' => array_values($names)]] : [],
            'why' => null, 'force' => false,
        ];
    }
    foreach ($d['volumes'] as $name => $_) {
        $name = (string) $name;
        $info = $d['volume_info'][$name] ?? ['path' => '', 'created' => null, 'anonymous' => false, 'project' => null, 'driver' => 'local', 'options' => []];
        $by = $volumeUsers[$name] ?? [];
        $size = $info['path'] !== '' ? ($cache['sizes'][$info['path']] ?? null) : null;
        $ok = $size && empty($size['error']);
        $notes = [];
        if ($info['project'] !== null) {
            $notes[] = ['why' => 'stack', 'name' => $stackOf[$info['project']] ?? $info['project'], 'exists' => isset($stackOf[$info['project']])];
        }
        $out[] = [
            'id' => "volume:$name", 'kind' => 'volume', 'name' => $name,
            'category' => $by ? 'used' : 'volume', 'anonymous' => $info['anonymous'], 'project' => $info['project'], 'driver' => $info['driver'],
            // into the storeroom first (copied) — or, another driver or mounted from elsewhere, removed for good
            'keep' => clVolumeKeepable(['driver' => $info['driver'], 'options' => $info['options'] ?? [], 'mountpoint' => $info['path']]),
            'bytes' => $ok ? $size['bytes'] : null, 'files' => $ok ? $size['files'] : null, 'newest' => $ok ? $size['newest'] : null,
            'measuring' => $info['path'] !== '' && $pending('measure:' . $info['path']),
            'created' => $info['created'], 'path' => $info['path'] !== '' ? $info['path'] : null,
            'used_by' => $users($by), 'notes' => $notes, 'why' => null, 'force' => false,
        ];
    }
    $b = clBuildKnown($cache);
    $run = clPruneRun();
    if ($run !== null || ($b['size'] ?? 0) > 0) {
        $out[] = ['id' => 'cache:build', 'kind' => 'cache', 'name' => 'build cache', 'category' => 'cache',
                  'bytes' => $run['bytes'] ?? $b['reclaimable'] ?? 0, 'total' => $b['size'] ?? $run['bytes'] ?? 0, 'count' => $run['count'] ?? $b['offered'] ?? 0,
                  'shared' => $b['shared'] ?? 0, 'in_use' => $b['in_use'] ?? 0, 'created' => null, 'path' => null, 'used_by' => [], 'notes' => [],
                  'why' => clBuildWhy($b, $run), 'force' => false];
    }
    return $out;
}

/**
 * What crashed drills of Mr. Restori's left (his throwaway containers, Kopia's temporary folder in its container, a
 * dump from Kopia in RAM): his drill's own look — drillLeftovers(), the sweeper's — never a second one; nothing when his
 * drill isn't there (the desk glob loads it with his desk). Quick on her every scan, deep on «Look again» ($deep) and
 * once an hour (drillLeftovers() keeps the time).
 */
function clDrillLeftovers(bool $deep = false): array
{
    if (!function_exists('drillLeftovers')) {
        return [];
    }
    try {
        return drillLeftovers($deep);
    } catch (Throwable $e) {
        logLine('Dustdevil: what a drill left — ' . $e->getMessage());
        return [];
    }
}

/** Her Docker room's rows for them: «What a drill left», removed for good through his sweeper */
function clDrillEntries(array $list): array
{
    return array_map(fn (array $x) => ['id' => $x['id'], 'kind' => 'drill', 'what' => $x['what'], 'name' => $x['name'], 'drill' => $x['drill'],
        'container' => $x['container'], 'category' => 'drill', 'bytes' => null, 'created' => $x['t'], 'path' => null, 'used_by' => [], 'notes' => [],
        'why' => null, 'force' => false], $list);
}

function clWrite(array $state): void
{
    try {
        writeAtomic(deskFile('cleanup'), jsonEncode($state));
    } catch (Throwable $e) {
        logLine('Dustdevil: ' . $e->getMessage());
    }
}

// ===================================================================== partner offices

/** The partner door's records in RAM (RUN_DIR/partner; tests: `$GLOBALS['clPartnerHost']['run']`) */
function clPartnerRunDir(): string
{
    return (string) ($GLOBALS['clPartnerHost']['run'] ?? partnerRunDir());
}

/**
 * Where a partner's dataset put away goes back (never mounted, so its «from» is /mnt/<its name>): where it was, only
 * as <pool>/UnraidSecretaryOffice-partners/<pair> or one of its units <…>/<pair>/<unit> (a pair still there: the
 * parent must exist for the rename) — anything else in a manifest has no way back ('').
 */
function clPartnerHome(array $it): string
{
    $ds = $it['dataset'] ?? null;
    $d = is_string($ds) ? partnerLookDataset($ds) : null;
    return $d !== null && !$d['trash'] && $d['id'] !== null && ($d['unit'] === null || clPartnerUnitOf($d['unit']) !== null) && clZfsNameOk($ds)
        && ($it['from'] ?? null) === "/mnt/$ds" ? dirname("/mnt/$ds") : '';
}

/** The unit a pair's unit dataset holds (share-appdata → share:appdata), only when the name is exactly the door's for it */
function clPartnerUnitOf(string $datasetUnit): ?string
{
    $unit = partnerLookUnit($datasetUnit);
    return preg_match(PARTNER_UNIT_RE, $unit) && str_replace(':', '-', $unit) === $datasetUnit ? $unit : null;
}

/**
 * A partner's dataset in her storeroom and where it was: the put-away one lies right in its pool's partners' place
 * (whole pairs next to themselves, a pair's unit one level up), of the same pair, the same pool
 */
function clPartnerTrashOk(string $zfs, string $dataset): bool
{
    $t = partnerLookDataset($zfs);
    $d = partnerLookDataset($dataset);
    return $t !== null && $d !== null && $t['trash'] && $t['unit'] === null && $t['id'] !== null && !$d['trash'] && $d['id'] === $t['id']
        && $d['pool'] === $t['pool'] && dirname($zfs) === $t['pool'] . '/' . PARTNER_PARENT
        && ($d['unit'] === null || clPartnerUnitOf($d['unit']) !== null);
}

/** Does a transfer of the door going on now name this pair's unit (its unit, or its dataset or one below it)? */
function clPartnerUnitBusy(array $doors, string $id, string $unit, string $dataset): bool
{
    foreach ($doors as $x) {
        if ($x['pair'] === $id && ($x['unit'] === $unit || $x['dataset'] === $dataset || str_starts_with($x['dataset'], "$dataset/"))) {
            return true;
        }
    }
    return false;
}

/**
 * What ended partnerships left (agent/lib/partnerlook.php): on the awake ZFS pools, every
 * <pool>/UnraidSecretaryOffice-partners/<pair> whose pair is gone from data/partner/pairs.json — a leftover of her
 * room «partners», its size ZFS's `used` (its units and their snapshots), `why` transfer while the door receives for
 * it; and of a pair still there every unit dataset <pair>/<unit> nothing came of for PARTNER_STALE_DAYS (category
 * `dropped`, `unit`, `pair_name`) — never one on its way (clPartnerUnitUnderway()). Also every dataset
 * of the partners' places (her storeroom's parked ones are found by it — never mounted) and the sleeping pools (not
 * looked at). Tests: `$GLOBALS['clPartnerHost']` = pools [awake, asleep], zfs (a callable
 * like run()), pairs (the file), run, alive.
 *
 * @return array{list: list<array>, there: array<string, true>, asleep: list<string>}
 */
function clPartners(?array $host = null): array
{
    $host ??= $GLOBALS['clPartnerHost'] ?? [];
    if (isset($host['pools'])) {
        [$awake, $asleep] = $host['pools'];
    } else {
        $names = [];
        $zpool = bin('zpool');
        [$exit, $out] = $zpool ? run([$zpool, 'list', '-H', '-o', 'name'], 30) : [1, ''];
        foreach ($exit === 0 ? rows($out) : [] as $f) {
            if (preg_match(PARTNER_POOL_RE, $f[0] ?? '')) {
                $names[] = $f[0];
            }
        }
        $split = poolsBySleep($names);
        [$awake, $asleep] = [$split['awake'], $split['asleep']];
    }
    $places = partnerLookPlaces($awake, $host['zfs'] ?? null) ?? [];
    $pairs = partnerLookPairs($host['pairs'] ?? null);
    // what still comes of each pair: a unit received within PARTNER_STALE_DAYS (received/<id>.json; since 1.60 the door
    // takes any unit — one that stopped coming keeps its snapshots for good, so she offers to put it away); without a
    // record of the pair nothing is known: nothing of it is dust
    $now = $host['now'] ?? time();
    $keeps = $received = [];
    foreach (partnerPairs($host['pairs'] ?? null) as $p) {
        $got = partnerReceived($p['id']);
        $keeps[$p['id']] = $got === null ? null : array_column(array_filter(partnerReceivedUnits($got, $now), fn ($u) => !$u['stale']), 'unit');
        $received[$p['id']] = array_keys((array) ($got['units'] ?? []));
    }
    $doors = partnerLookDoors($host['run'] ?? partnerRunDir(), $host['alive'] ?? null);
    $busy = array_flip(array_column($doors, 'pair'));
    $list = $there = $first = [];
    foreach ($places as $pool => $pl) {
        $there[$pl['dataset']] = true;
        foreach ($pl['trash'] as $ds => $_) {
            $there[$ds] = true;
        }
        foreach ($pl['ids'] as $id => $x) {
            $there[$x['dataset']] = true;
            if (isset($pairs[$id])) {
                // a pair of today: the door keeps its copies — but a unit that stopped coming (stale) is dust
                foreach ($x['units'] as $uds => $used) {
                    $uds = (string) $uds;
                    $unit = clPartnerUnitOf($uds);
                    if ($unit === null || !isset($keeps[$id]) || in_array($unit, $keeps[$id], true)) {
                        continue;
                    }
                    // the door's earlier copy of a unit (<unit>.old-<time>, 2026-10-28) is no unit that stopped coming: the
                    // Team Lead's card shows it with its size and lets it go — never listed here as «no longer kept»
                    if (partnerAsideOf($uds, $received[$id] ?? []) !== null) {
                        continue;
                    }
                    $ds = $x['dataset'] . "/$uds";
                    // a unit the door receives right now comes again — never «no longer kept» (2.0.0: two units in their
                    // first transfer were listed so, label «receiving»); one never received yet waits for its age below
                    if (clPartnerUnitBusy($doors, (string) $id, $unit, $ds)) {
                        continue;
                    }
                    $item = ['id' => "partner:$pool/$id/$uds", 'kind' => 'partner', 'category' => 'dropped', 'name' => (string) $id, 'pool' => (string) $pool,
                             'pair_name' => $pairs[$id]['name'], 'unit' => $unit, 'dataset' => $ds, 'bytes' => $used, 'snaps' => $x['unit_snaps'][$uds] ?? null,
                             'units' => [$unit], 'why' => null, 'force' => false, 'used_by' => [], 'notes' => [], 'path' => null];
                    if (in_array($unit, $received[$id] ?? [], true)) {
                        $list[] = $item;            // received once and nothing since PARTNER_STALE_DAYS: it stopped coming
                    } else {
                        $first[$ds] = $item;
                    }
                }
                continue;
            }
            $units = array_map('partnerLookUnit', array_map('strval', array_keys($x['units'])));
            sort($units);
            $list[] = ['id' => "partner:$pool/$id", 'kind' => 'partner', 'category' => 'leftover', 'name' => (string) $id, 'pool' => (string) $pool,
                       'dataset' => $x['dataset'], 'bytes' => $x['used'], 'snaps' => $x['snaps'], 'units' => $units,
                       'why' => isset($busy[$id]) ? 'transfer' : null, 'force' => false, 'used_by' => [], 'notes' => [], 'path' => null];
        }
    }
    if ($first) {
        $born = clPartnerUnitsBorn(array_keys($first), $host['zfs'] ?? null);
        foreach ($first as $ds => $item) {
            if (!clPartnerUnitUnderway($born[$ds] ?? null, $now)) {
                $list[] = $item;
            }
        }
    }
    return ['list' => $list, 'there' => $there, 'asleep' => array_values($asleep)];
}

/**
 * When the datasets of units never received yet came into being here (ZFS's `creation`, -p: seconds): ONE `zfs get` for
 * all of them, only lines in exactly its shape; a dataset zfs doesn't answer for is missing (unknown).
 *
 * @param list<string> $datasets
 * @return array<string, int>
 */
function clPartnerUnitsBorn(array $datasets, ?callable $zfs = null): array
{
    $datasets = array_values(array_filter($datasets, fn ($d) => is_string($d) && clZfsNameOk($d)));
    if (!$datasets) {
        return [];
    }
    $zfs ??= function (array $args): array {
        $bin = partnerBin('zfs');
        return $bin === null ? [127, ''] : run(array_merge([$bin], $args), 60);
    };
    [, $text] = $zfs(array_merge(['get', '-Hp', '-o', 'name,property,value', 'creation'], $datasets));
    $out = [];
    foreach (preg_split('/\n/', (string) $text) ?: [] as $line) {
        $f = explode("\t", trim($line));
        if (count($f) === 3 && $f[1] === 'creation' && in_array($f[0], $datasets, true) && preg_match('/^[1-9]\d{0,11}$/D', $f[2])) {
            $out[$f[0]] = (int) $f[2];
        }
    }
    return $out;
}

/**
 * Is a unit of a pair of today that was never received here (not in received/<id>.json) still on its way — its first
 * transfer going on or waiting to go on — rather than one that stopped coming? The door writes a unit into its record
 * only once a transfer of it went through, so a first transfer (hours or days for a big share, interrupted and resumed
 * with `zfs recv -s`) has a dataset here and no record: it is not dust. Its age is its dataset's `creation` (the start
 * of the first receive; a partial receive keeps it, and its resume token carries no time). Younger than
 * PARTNER_STALE_DAYS: on its way, not listed. Older: a first transfer that never finished and nothing finished since —
 * listed as «no longer kept» like a unit that stopped coming, else it would stay for good (a first transfer resumed for
 * longer than that is listed between its parts; putting it away is the user's click, never while the door receives,
 * and goes into her storeroom). Unknown age (zfs didn't say): on its way — what isn't known is never dust.
 */
function clPartnerUnitUnderway(?int $born, int $now): bool
{
    return $born === null || $now - $born <= PARTNER_STALE_DAYS * 86400;
}

// ===================================================================== trash

/**
 * The trash folders: the flash (templates, stacks there), next to a compose
 * root elsewhere, in appdata, domains and isos on each pool, and in libvirt.img —
 * by the storeroom's name now (CL_TRASH); clTrashBoth() adds the old name's folder
 * at each place for reading
 */
function clTrashRoots(array $places, array $vms, array $extra = []): array
{
    $roots = [CL_FLASH . '/' . CL_TRASH => 'flash'];
    $compose = clComposeRoot();
    if (!under($compose, '/boot')) {
        $roots[dirname($compose) . '/' . CL_TRASH] = 'compose';
    }
    foreach ($places as $where => $share) {
        foreach ($share['places'] as $p) {
            $roots[$p['path'] . '/' . CL_TRASH] ??= $where;
        }
    }
    if ($vms['ok']) {
        $roots[CL_LIBVIRT . '/' . CL_TRASH] = 'libvirt';
    }
    // Docker's volumes: copied into the storeroom beside Docker's data (clVolumePlace(), set by clScan() — awake only)
    if (is_string($GLOBALS['clCtx']['volumes'] ?? null)) {
        $roots[$GLOBALS['clCtx']['volumes']] ??= 'docker';
    }
    // Mr. Restori's leftovers go into the storeroom on their own filesystem, in their share (clLeftoverTrash())
    foreach ($extra as $root) {
        $roots[$root] ??= 'share';
    }
    // stray templates go into the storeroom of whatever share they lie in — and a share's storeroom travels with Ms.
    // Moverelli's run (or Unraid's mover) like any folder, onto an array disk too (C-M9): every awake pool and array disk
    $ctx = $GLOBALS['clCtx'];
    foreach ($ctx['roots'] as $name => $r) {
        foreach (clPoolAsleep($name, $ctx['asleep']) ? [] : clShareStorerooms($name) as $d) {
            $roots[dirname($d) . '/' . CL_TRASH] ??= 'share';
        }
    }
    return $roots;
}

/** Where pools and array disks are mounted ($GLOBALS['clMnt']: the tests' stand-in for /mnt) */
function clMnt(): string
{
    return (string) ($GLOBALS['clMnt'] ?? '/mnt');
}

/** The share storerooms (either name) in the top folders of one pool or array disk — only ever called for an awake one */
function clShareStorerooms(string $root): array
{
    $mnt = clMnt();
    return array_merge(glob("$mnt/$root/*/" . CL_TRASH, GLOB_ONLYDIR) ?: [], glob("$mnt/$root/*/" . CL_TRASH_OLD, GLOB_ONLYDIR) ?: []);
}

/**
 * C-M9 (2026-10-19): her share storerooms on sleeping pools and array disks — never woken on her own, so said «not looked
 * at» (the room's callout with «wake»). Named while a storeroom lay there at her last look there, or she never looked
 * there; one she found without a storeroom the last time stays quiet (an array's disks sleep most of the day). $seen:
 * root name => a storeroom there at her last look (her cache's 'storerooms'), returned brought up to date.
 *
 * @return array{asleep: list<string>, seen: array<string, bool>}
 */
function clStoreroomLook(array $seen): array
{
    $ctx = $GLOBALS['clCtx'];
    $out = ['asleep' => [], 'seen' => []];
    foreach ($ctx['roots'] as $name => $_) {
        $name = (string) $name;
        if (!clPoolAsleep($name, $ctx['asleep'])) {
            $out['seen'][$name] = (bool) clShareStorerooms($name);
            continue;
        }
        if (is_bool($seen[$name] ?? null)) {
            $out['seen'][$name] = $seen[$name];
        }
        if ($seen[$name] ?? true) {
            $out['asleep'][] = $name;
        }
    }
    return $out;
}

/** The old script's trash: on the flash, next to the compose root, in a share's top folder on awake pools and disks */
function clLegacyRoots(): array
{
    $found = [CL_FLASH . '/' . CL_LEGACY => true];
    $compose = clComposeRoot();
    if (!under($compose, '/boot')) {
        $found[dirname($compose) . '/' . CL_LEGACY] = true;
    }
    $ctx = $GLOBALS['clCtx'];
    foreach ($ctx['roots'] as $name => $_) {
        if (!clPoolAsleep($name, $ctx['asleep'])) {
            foreach (glob("/mnt/$name/*/" . CL_LEGACY, GLOB_ONLYDIR) ?: [] as $d) {
                $found[$d] = true;
            }
        }
    }
    return array_keys(array_filter($found, fn ($_, $d) => is_dir($d) && !is_link($d), ARRAY_FILTER_USE_BOTH));
}

/** A storeroom root and the folder of the old name at the same place (issue #7): both are read as hers */
function clTrashBoth(string $root): array
{
    return storeroomName(basename($root)) ? [dirname($root) . '/' . CL_TRASH, dirname($root) . '/' . CL_TRASH_OLD] : [$root];
}

/** A dataset she put away next to a storeroom: <storeroom>-<stamp>-<name>, with either name of it */
function clTrashDataset(string $base): bool
{
    return str_starts_with($base, CL_TRASH . '-') || str_starts_with($base, CL_TRASH_OLD . '-');
}

/** Mr. Restori's set-aside folders she looks at: on the flash, and in libvirt.img while it is mounted */
function clAsideRoots(bool $libvirt): array
{
    return array_merge([CL_FLASH . '/' . CL_RESTORE_ASIDE], $libvirt ? [CL_LIBVIRT . '/' . CL_RESTORE_ASIDE] : []);
}

/**
 * Issue #7: the storeroom and Mr. Restori's set-aside folder became hidden folders. Once per place (per agent run)
 * the folder of the old name is moved over — only the old one there: renamed (a ZFS dataset of its own named like it:
 * zfs rename, its children along, only while its mountpoint follows the name); both there: the old one's runs renamed
 * into the new one one by one (a run whose name is taken gets a suffix -N; a set-aside time that is taken stays — his
 * journals name it by its time), then the empty old folder removed. Only rename, never a copy: whatever fails is said
 * in the log and the old folder stays, read as hers anyway (clTrashBoth(), officeHiddenNow()). $places are the places
 * she looks at now — never one on a sleeping disk: that one is done the next time she looks there. Nothing while the
 * engine's lock is held (a backup reading, a restore writing) or a job of hers works inside the old folder: the next
 * look tries again. Tests: `$GLOBALS['clMigrateHost']` = mounts (mount point => [fs, source]), zfs (a callable like
 * run(), given zfs's arguments), busy.
 *
 * @param list<string> $places storeroom roots (either name) and set-aside roots
 * @return array<string, string> new place => renamed | merged | partly | failed | busy (what this call did)
 */
function clTrashMigrate(array $places): array
{
    $host = $GLOBALS['clMigrateHost'] ?? [];
    $done = &$GLOBALS['clTrashMigrated'];
    $done ??= [];
    $out = [];
    $mounts = null;
    foreach ($places as $place) {
        $name = basename($place);
        $aside = in_array($name, [CL_RESTORE_ASIDE, CL_RESTORE_ASIDE_OLD], true);
        if (!$aside && !storeroomName($name)) {
            continue;
        }
        $new = dirname($place) . '/' . ($aside ? CL_RESTORE_ASIDE : CL_TRASH);
        $old = dirname($place) . '/' . ($aside ? CL_RESTORE_ASIDE_OLD : CL_TRASH_OLD);
        if (isset($done[$new])) {
            continue;
        }
        clearstatcache();
        if (is_link($old) || !is_dir($old)) {
            $done[$new] = true;                       // nothing of the old name here
            continue;
        }
        if (($host['busy'] ?? backupLockHolder() !== null) || clTrashMigrateBusy($old)) {
            $out[$new] = 'busy';                       // looked at again next time
            continue;
        }
        $done[$new] = true;
        if (!file_exists($new) && !is_link($new)) {
            $mounts ??= $host['mounts'] ?? array_column(array_map(fn ($m) => [$m['mount'], [$m['fs'], $m['source']]], mountTable()), 1, 0);
            $out[$new] = clTrashMigrateRename($old, $new, $mounts[$old] ?? null, $host['zfs'] ?? null);
            continue;
        }
        if (is_link($new) || !is_dir($new)) {
            logLine("Dustdevil could not move $old over to $new: something else has that name — the old folder stays in use");
            $out[$new] = 'failed';
            continue;
        }
        // both there: the runs one by one (a rename each — on another filesystem it fails, and that run stays)
        $moved = $left = 0;
        foreach (@scandir($old) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $to = clTrashMigrateName($n, $new, $aside);
            if ($to === null || is_link("$old/$n") || !@rename("$old/$n", "$new/$to")) {
                $left++;
                logLine("Dustdevil could not move $old/$n over to $new" . ($to === null ? ' (not one of hers, or its name is taken)' : ': '
                    . preg_replace('/^rename\([^)]*\):\s*/', '', (string) (error_get_last()['message'] ?? ''))));
                continue;
            }
            $moved++;
        }
        if ($left === 0 && @rmdir($old)) {
            logLine("Dustdevil moved $moved run(s) from $old over to $new (issue #7) and removed the old folder");
            $out[$new] = 'merged';
        } else {
            logLine("Dustdevil moved $moved run(s) from $old over to $new; $left stay there — the old folder stays in use");
            $out[$new] = 'partly';
        }
    }
    return $out;
}

/** Only the old folder: one rename (a dataset named like it: zfs rename, while its mountpoint follows the name) */
function clTrashMigrateRename(string $old, string $new, ?array $mount, ?callable $zfs): string
{
    if ($mount !== null) {
        [$fs, $ds] = $mount;
        $zfs ??= fn (array $args) => run(array_merge(['zfs'], $args), 120);
        if ($fs !== 'zfs' || basename($ds) !== basename($old) || !clZfsNameOk($ds)) {
            logLine("Dustdevil could not move $old over to $new: it is a filesystem of its own ($fs $ds) — the old folder stays in use");
            return 'failed';
        }
        [$exit, $src] = $zfs(['get', '-H', '-o', 'source', 'mountpoint', $ds]);
        $src = trim((string) $src);
        if ($exit !== 0 || ($src !== 'default' && !str_starts_with($src, 'inherited'))) {
            logLine("Dustdevil could not move $old over to $new: the dataset $ds has a mountpoint of its own — the old folder stays in use");
            return 'failed';
        }
        $to = dirname($ds) . '/' . basename($new);
        // every mount of its snapshots down first (zfsRenameFree(): the OpenZFS 2.4.4 panic) — what holds one keeps the old folder
        if ($left = zfsRenameFree($ds, 'Ms. Dustdevil')) {
            logLine("Dustdevil could not move $old over to $new: snapshots of $ds are still mounted at " . implode(', ', array_column($left, 'path')) . ' — the old folder stays in use');
            return 'failed';
        }
        [$exit, , $err] = $zfs(['rename', $ds, $to]);
        if ($exit !== 0) {
            logLine("Dustdevil could not move $old over to $new: zfs rename $ds: " . trim((string) $err) . ' — the old folder stays in use');
            return 'failed';
        }
        logLine("Dustdevil renamed the dataset $ds to $to (issue #7: the storeroom is a hidden folder now)");
        return 'renamed';
    }
    if (!@rename($old, $new)) {
        logLine("Dustdevil could not move $old over to $new: " . preg_replace('/^rename\([^)]*\):\s*/', '', (string) (error_get_last()['message'] ?? ''))
            . ' — the old folder stays in use');
        return 'failed';
    }
    logLine("Dustdevil renamed $old to $new (issue #7: the storeroom is a hidden folder now)");
    return 'renamed';
}

/**
 * The name a run of the old folder gets in the new one: its own, or — taken — its time with a suffix -N (a run being
 * emptied keeps .purging at the end); a set-aside time of Mr. Restori's only as it is. Null: not a run (stays there).
 */
function clTrashMigrateName(string $n, string $new, bool $aside): ?string
{
    $free = fn (string $x) => !file_exists("$new/$x") && !is_link("$new/$x") && ($aside || (!file_exists("$new/$x.purging") && !file_exists("$new/" . preg_replace('/\.purging$/', '', $x))));
    if ($aside) {
        return preg_match('/^\d{8}-\d{6}$/D', $n) && $free($n) ? $n : null;
    }
    if (!preg_match('/^(\d{8}-\d{6})(-\d+)?(\.purging)?$/D', $n, $m)) {
        return null;
    }
    if ($free($n)) {
        return $n;
    }
    $tail = ($m[3] ?? '') !== '' ? '.purging' : '';
    for ($i = 2; $i < 1000; $i++) {
        if ($free("{$m[1]}-$i$tail")) {
            return "{$m[1]}-$i$tail";
        }
    }
    return null;
}

/** Does a job of hers (a purge, a measurement) work inside this folder right now, or wait to? */
function clTrashMigrateBusy(string $old): bool
{
    $jobs = $GLOBALS['clJobs'] ?? ['queue' => [], 'running' => []];
    foreach (array_merge(array_keys($jobs['running']), array_keys($jobs['queue'])) as $key) {
        if (str_contains((string) $key, "$old/") || str_ends_with((string) $key, $old)) {
            return true;
        }
    }
    return false;
}

function clStampTime(string $stamp, string $path): int
{
    $t = preg_match('/^(\d{8}-\d{6})/', $stamp, $m) ? DateTime::createFromFormat('Ymd-His', $m[1]) : false;
    return $t ? $t->getTimestamp() : (int) @filemtime($path);
}

/**
 * An "as" of a manifest entry as Ms. Dustdevil writes it: "<kind folder>/<name>"
 * (strays and icons one folder deeper), inside the run folder, the folder
 * matching the kind — or "@<pool>/…/<storeroom>-<this run>-<name>" for a dataset (either
 * name of the storeroom; a run moved over from the old folder with a clash suffix -N
 * still owns the datasets named by its stamp without it). Nothing with "..", ".",
 * empty parts or control characters.
 */
function clTrashAsOk(string $as, string $kind, string $stamp): bool
{
    if (str_starts_with($as, '@')) {
        $ds = substr($as, 1);
        $base = basename($ds);
        $own = false;
        foreach (array_unique([$stamp, preg_replace('/^(\d{8}-\d{6})-\d+$/D', '$1', $stamp)]) as $st) {
            $own = $own || str_starts_with($base, CL_TRASH . "-$st-") || str_starts_with($base, CL_TRASH_OLD . "-$st-");
        }
        return clZfsNameOk($ds) && str_contains($ds, '/') && $own
            && in_array($kind, ['appdata', 'domain', 'iso', 'leftover', 'partner'], true)
            && ($kind !== 'partner' || (($d = partnerLookDataset($ds)) !== null && $d['trash'] && $d['unit'] === null));
    }
    if ($as === '' || strlen($as) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $as)) {
        return false;
    }
    $parts = explode('/', $as);
    foreach ($parts as $p) {
        if ($p === '' || $p === '.' || $p === '..') {
            return false;
        }
    }
    $deep = in_array($parts[0], ['strays', 'icons', 'restore', 'packages'], true);
    return (CL_KINDS[$parts[0]] ?? null) === $kind && count($parts) === ($deep ? 3 : 2);
}

/** An absolute path without "..", ".", empty parts or control characters (a manifest's "from") */
function clTrashPathOk(string $path): bool
{
    if (!str_starts_with($path, '/') || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path)) {
        return false;
    }
    foreach (explode('/', substr($path, 1)) as $p) {
        if ($p === '' || $p === '.' || $p === '..') {
            return false;
        }
    }
    return true;
}

/** A ZFS dataset name: <pool>/<child>…, ZFS's own characters, no "." or ".." parts */
function clZfsNameOk(string $name): bool
{
    if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9_.:/ -]{0,250}\z#', $name)) {
        return false;
    }
    foreach (explode('/', $name) as $p) {
        if ($p === '' || $p === '.' || $p === '..') {
            return false;
        }
    }
    return true;
}

/** Every folder between the run folder and an entry is a real folder, no link (else a rename would reach elsewhere) */
function clRunPathOk(string $runPath, string $as): bool
{
    if (is_link($runPath) || !is_dir($runPath)) {
        return false;
    }
    $parts = explode('/', $as);
    array_pop($parts);
    $at = $runPath;
    foreach ($parts as $p) {
        $at .= "/$p";
        if (is_link($at) || !is_dir($at)) {
            return false;
        }
    }
    return true;
}

function clTrashRuns(array $places, array $vms, array $extra = [], array $zfsThere = [], array $zfsAsleep = []): array
{
    $runs = [];
    $datasets = [];
    foreach (mountTable() as $m) {
        $datasets[$m['source']] = $m['mount'];
    }
    $scan = [];
    foreach (clTrashRoots($places, $vms, $extra) as $root => $where) {
        foreach (clTrashBoth($root) as $r) {
            $scan[$r] ??= $where;
        }
    }
    foreach ($scan as $root => $where) {
        if (!is_dir($root) || is_link($root)) {
            continue;
        }
        foreach (@scandir($root) ?: [] as $stamp) {
            $path = "$root/$stamp";
            if (!preg_match('/^\d{8}-\d{6}(-\d+)?(\.purging)?$/', $stamp) || !is_dir($path) || is_link($path)) {
                continue;
            }
            $purging = str_ends_with($stamp, '.purging');
            $manifest = readJson("$path/manifest.json") ?? [];
            $items = [];
            $known = [];
            $runStamp = preg_replace('/\.purging$/', '', $stamp);
            $runTime = (int) ($manifest['time'] ?? clStampTime($stamp, $path));
            foreach ((array) ($manifest['items'] ?? []) as $it) {
                // the manifest lies in a folder others may write to: only entries of the shape Ms. Dustdevil writes count
                if (!is_array($it) || !is_string($it['as'] ?? null) || !in_array($it['kind'] ?? '', CL_KINDS, true)
                    || !clTrashAsOk($it['as'], $it['kind'], $runStamp)) {
                    continue;
                }
                // a Docker volume: its record (name, driver, labels) exactly as she writes it, or it doesn't count
                $volume = $it['kind'] === 'volume' ? clVolumeRecord($it['volume'] ?? null, basename($it['as'])) : null;
                if ($it['kind'] === 'volume' && $volume === null) {
                    continue;
                }
                $known[$it['as']] = true;
                $known[dirname($it['as'])] = true;            // strays/<folder hash>/
                $zfs = str_starts_with($it['as'], '@') ? substr($it['as'], 1) : null;
                // a partner's dataset is never mounted (legacy/none): there when zfs lists it; on a sleeping pool not looked at
                $asleep = $zfs !== null && $it['kind'] === 'partner' && in_array(strtok($zfs, '/'), $zfsAsleep, true);
                $items[] = [
                    'id'      => "$path|{$it['as']}",
                    'kind'    => $it['kind'],
                    'name'    => (string) ($it['name'] ?? basename($it['as'])),
                    'label'   => (string) ($it['label'] ?? ''),
                    // where it came from — Mr. Restori's set-aside folder under its name now (issue #7: moved over)
                    'from'    => is_string($it['from'] ?? null) && clTrashPathOk($it['from']) ? officeHiddenNow($it['from']) : null,
                    'as'      => $it['as'],
                    'dataset' => $zfs !== null && is_string($it['dataset'] ?? null) && clZfsNameOk($it['dataset']) ? $it['dataset'] : null,
                    'zfs'     => $zfs,
                    'zfs_path' => $zfs !== null ? ($datasets[$zfs] ?? null) : null,
                    'present' => $zfs !== null ? isset($datasets[$zfs]) || isset($zfsThere[$zfs]) || $asleep : file_exists("$path/{$it['as']}"),
                    'asleep'  => $asleep,
                    'volumes' => array_values(array_filter((array) ($it['volumes'] ?? []), fn ($v) => is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,254}\z/', $v))),
                    'images'  => array_values(array_filter((array) ($it['images'] ?? []), fn ($v) => is_string($v) && preg_match('#^[A-Za-z0-9][A-Za-z0-9._/:@-]{0,511}\z#', $v))),
                    'drill_copy' => $purging ? null : clDrillCopyView($it, $path, $runTime),
                ] + ($volume !== null ? ['volume' => $volume] : []);
            }
            // whatever is in there without a manifest entry (shown, can't go back)
            foreach (CL_KINDS as $dir => $kind) {
                foreach (@scandir("$path/$dir") ?: [] as $n) {
                    if ($n !== '.' && $n !== '..' && !isset($known["$dir/$n"])) {
                        $items[] = ['id' => "$path|$dir/$n", 'kind' => $kind,
                                    'name' => $n, 'label' => '', 'from' => null, 'as' => "$dir/$n", 'present' => true, 'asleep' => false, 'volumes' => [], 'images' => [], 'dataset' => null, 'zfs' => null, 'zfs_path' => null];
                    }
                }
            }
            $runs[] = ['id' => $path, 'path' => $path, 'root' => $root, 'where' => $where, 'legacy' => false, 'purging' => $purging,
                       'stamp' => preg_replace('/\.purging$/', '', $stamp), 'time' => $runTime,
                       'items' => $items];
        }
    }
    foreach (clLegacyRoots() as $root) {
        foreach (@scandir($root) ?: [] as $stamp) {
            $path = "$root/$stamp";
            if ($stamp === '.' || $stamp === '..' || is_link($path)) {
                continue;
            }
            $purging = str_ends_with($stamp, '.purging');
            $items = [];
            if (is_dir($path) && !$purging) {
                foreach (@scandir($path) ?: [] as $n) {
                    if ($n === '.' || $n === '..') {
                        continue;
                    }
                    if (in_array($n, ['templates', 'compose'], true) && is_dir("$path/$n")) {
                        foreach (@scandir("$path/$n") ?: [] as $x) {
                            if ($x !== '.' && $x !== '..') {
                                $items[] = ['id' => "$path|$n/$x", 'kind' => $n === 'templates' ? 'template' : 'stack', 'name' => $x, 'label' => '',
                                            'from' => null, 'as' => "$n/$x", 'present' => true, 'asleep' => false, 'volumes' => [], 'images' => [], 'dataset' => null, 'zfs' => null, 'zfs_path' => null];
                            }
                        }
                    } else {
                        $items[] = ['id' => "$path|$n", 'kind' => 'appdata', 'name' => $n, 'label' => '', 'from' => null, 'as' => $n,
                                    'present' => true, 'asleep' => false, 'volumes' => [], 'images' => [], 'dataset' => null, 'zfs' => null, 'zfs_path' => null];
                    }
                }
            }
            $runs[] = ['id' => $path, 'path' => $path, 'root' => $root, 'where' => 'legacy', 'legacy' => true, 'purging' => $purging,
                       'stamp' => preg_replace('/\.purging$/', '', $stamp), 'time' => clStampTime($stamp, $path), 'items' => $items];
        }
    }
    return $runs;
}

// --------------------------------------------------------------------- Mr. Restori's drill copies (2026-10-21)
// Each drill's share step leaves its scratch folder in her storeroom of that share. The owner's decision: they empty
// themselves — only an entry the drill put there whose files are still exactly the copies it verified (name, size and
// sha256 as recorded at the drill), CL_DRILL_DAYS after it was put there. Anything changed, added or not verifiable
// stays and is plain storeroom content; nothing else in a storeroom is ever emptied on its own.

const CL_DRILL_DAYS  = 7;
const CL_DRILL_NAME  = '/^\.uso-drill-(\d{8}-\d{6}-[0-9a-f]{4})$/D';      // his scratch folder: .uso-drill-<drill id>
const CL_DRILL_LOOK  = 3600;                                           // her tick looks for due ones once an hour
const CL_DRILL_FILES = 20;

/** The copies a drill verified, exactly in the shape drillDoShareFile() records: [{name, bytes, sha256}], plain names */
function clDrillFilesOk(mixed $files): bool
{
    if (!is_array($files) || !$files || !array_is_list($files) || count($files) > CL_DRILL_FILES) {
        return false;
    }
    $seen = [];
    foreach ($files as $f) {
        if (!is_array($f) || count($f) !== 3 || !is_string($f['name'] ?? null) || !is_int($f['bytes'] ?? null) || !is_string($f['sha256'] ?? null)
            || $f['bytes'] < 0 || !preg_match('/^[0-9a-f]{64}$/D', $f['sha256']) || in_array($f['name'], ['', '.', '..'], true)
            || strlen($f['name']) > 255 || preg_match('#[/\x00-\x1f\x7f]#', $f['name']) || isset($seen[$f['name']])) {
            return false;
        }
        $seen[$f['name']] = true;
    }
    return true;
}

/**
 * A storeroom entry Mr. Restori's drill put there: his scratch folder (kind leftover, `.uso-drill-<id>` its name, the
 * end of its "as" and of where it came from) — with the copies the drill verified (the entry's `drill`; an entry of an
 * older office: his journal of that drill, if it still has them) or files null (not verifiable: emptied only by hand).
 * Anything else: null.
 *
 * @return ?array{id: string, files: ?list<array{name: string, bytes: int, sha256: string}>}
 */
function clDrillEntry(array $it): ?array
{
    $name = (string) ($it['name'] ?? '');
    if (($it['kind'] ?? '') !== 'leftover' || !preg_match(CL_DRILL_NAME, $name, $m) || !is_string($it['as'] ?? null) || basename($it['as']) !== $name
        || !is_string($it['from'] ?? null) || basename($it['from']) !== $name) {
        return null;
    }
    $rec = $it['drill'] ?? null;
    if (is_array($rec) && ($rec['id'] ?? null) === $m[1] && clDrillFilesOk($rec['files'] ?? null)) {
        return ['id' => $m[1], 'files' => $rec['files']];
    }
    foreach (function_exists('drillJournal') ? (array) ((drillJournal($m[1]) ?? [])['made'] ?? []) : [] as $x) {
        if (is_array($x) && ($x['kind'] ?? '') === 'scratch' && ($x['name'] ?? null) === $it['from'] && clDrillFilesOk($x['files'] ?? null)) {
            return ['id' => $m[1], 'files' => $x['files']];
        }
    }
    return ['id' => $m[1], 'files' => null];
}

/**
 * The drill's folder in the storeroom still holds exactly its verified copies: a real folder (no link on the way),
 * nothing else in it, each a plain file of the recorded size — with $sums also the recorded sha256 (read only when it
 * is due). Changed, added, missing or unreadable: false.
 */
function clDrillIntact(string $runPath, string $as, array $files, bool $sums): bool
{
    clearstatcache();
    $dir = "$runPath/$as";
    if (!clRunPathOk($runPath, $as) || is_link($dir) || !is_dir($dir)) {
        return false;
    }
    $names = @scandir($dir);
    if ($names === false) {
        return false;
    }
    $names = array_values(array_diff($names, ['.', '..']));
    sort($names);
    $want = array_column($files, 'name');
    sort($want);
    if ($names !== $want) {
        return false;
    }
    foreach ($files as $f) {
        $p = "$dir/{$f['name']}";
        if (is_link($p) || !is_file($p) || @filesize($p) !== $f['bytes']) {
            return false;
        }
        if ($sums && !hash_equals($f['sha256'], (string) @hash_file('sha256', $p))) {
            return false;
        }
    }
    return true;
}

/**
 * What her storeroom list says of a drill's entry: `until` = when it empties itself (still exactly the drill's copies
 * by name and size; the sha256 is read when it is due), or null for one that can't be verified (an older drill's: «empty
 * it by hand»). A changed one (here, or found changed when it was due): null — plain storeroom content.
 *
 * @return ?array{id: string, until: ?int}
 */
function clDrillCopyView(array $it, string $runPath, int $runTime): ?array
{
    $d = clDrillEntry($it);
    if ($d === null) {
        return null;
    }
    if ($d['files'] === null) {
        return ['id' => $d['id'], 'until' => null];
    }
    if (isset(clCache()['drill_changed']["$runPath|{$it['as']}"]) || !clDrillIntact($runPath, (string) $it['as'], $d['files'], false)) {
        return null;
    }
    return ['id' => $d['id'], 'until' => $runTime + CL_DRILL_DAYS * 86400];
}

/** Her tick's part: once an hour the due drill copies of her last look (clDrillCopiesEmpty()) */
function clDrillCopiesTick(): void
{
    static $at = null;
    $now = time();
    if ($at !== null && $now >= $at && $now - $at < CL_DRILL_LOOK) {
        return;
    }
    $at = $now;
    clDrillCopiesEmpty($now);
}

/**
 * The drill copies due by her last look ($runs: tests) emptied: each looked at anew — its pool or disk awake (never
 * woken), its manifest entry still the drill's, its files still exactly the verified copies (sha256 read now) — then
 * its files and folder removed and the entry gone from the manifest (a run with nothing left goes). Nothing while a
 * backup runs, nor while neither she nor Mr. Restori is hired. A changed one is kept for good (noted once). The ids gone.
 * $host: tests only — hired (ids), busy (bool), asleep (sleepingDisks()).
 *
 * @return list<string>
 */
function clDrillCopiesEmpty(int $now, ?array $runs = null, array $host = []): array
{
    if (!array_intersect(['cleanup', 'restore'], $host['hired'] ?? staffHired()) || ($host['busy'] ?? clBackupBusy())) {
        return [];
    }
    $runs ??= $GLOBALS['clState']['trash']['runs'] ?? [];
    $asleep = $host['asleep'] ?? null;
    $gone = [];
    foreach (is_array($runs) ? $runs : [] as $run) {
        if (!is_array($run) || !empty($run['purging']) || !empty($run['legacy']) || !is_string($run['path'] ?? null) || !is_string($run['root'] ?? null)) {
            continue;
        }
        foreach ((array) ($run['items'] ?? []) as $it) {
            $until = $it['drill_copy']['until'] ?? null;
            if (!is_int($until) || $until > $now || !preg_match('#^' . preg_quote(clMnt(), '#') . '/([^/]+)/#', $run['path'], $m)) {
                continue;
            }
            $asleep ??= sleepingDisks();
            if (clPoolAsleep($m[1], $asleep)) {
                continue;                                       // never woken: emptied once it is awake
            }
            $raw = null;
            foreach ((array) ((readJson("{$run['path']}/manifest.json") ?? [])['items'] ?? []) as $x) {
                if (is_array($x) && ($x['as'] ?? null) === $it['as']) {
                    $raw = $x;
                }
            }
            $d = $raw !== null && clTrashAsOk((string) $raw['as'], 'leftover', basename($run['path'])) ? clDrillEntry($raw) : null;
            if ($d === null || $d['files'] === null) {
                continue;
            }
            $dir = "{$run['path']}/{$raw['as']}";
            if (!clDrillIntact($run['path'], (string) $raw['as'], $d['files'], true)) {
                $cache = clCache();
                if (!isset($cache['drill_changed']["{$run['path']}|{$raw['as']}"])) {
                    $cache['drill_changed']["{$run['path']}|{$raw['as']}"] = $now;
                    $cache['drill_changed'] = array_slice($cache['drill_changed'], -50, null, true);     // the newest: a run's stamp never comes back
                    clSaveCache($cache);
                    logLine("Dustdevil keeps the drill copy $dir: it is no longer exactly what drill {$d['id']} verified — it stays in her storeroom");
                }
                continue;
            }
            $ok = true;
            foreach ($d['files'] as $f) {
                $ok = @unlink("$dir/{$f['name']}") && $ok;
            }
            if (!$ok || !@rmdir($dir)) {
                logLine("Dustdevil: the drill copy $dir could not be emptied");
                continue;
            }
            clRestoreForget(['path' => $run['path'], 'root' => $run['root'], 'time' => (int) ($run['time'] ?? 0)], ['as' => $raw['as']]);
            logLine("Dustdevil emptied the drill copy $dir (drill {$d['id']}, in her storeroom since " . date('Y-m-d', (int) ($run['time'] ?? 0))
                . '): exactly the copies the drill verified');
            $gone[] = (string) $it['id'];
        }
    }
    if ($gone && is_array($GLOBALS['clState'] ?? null)) {
        // her last look without them (her next tour looks anew)
        $state = $GLOBALS['clState'];
        $left = [];
        foreach ($state['trash']['runs'] as $run) {
            $run['items'] = array_values(array_filter($run['items'], fn ($x) => !in_array($x['id'], $gone, true)));
            if ($run['items'] || !empty($run['legacy'])) {
                $left[] = $run;
            }
        }
        $state['trash']['runs'] = $left;
        $state['trash']['bytes'] = array_reduce($left, fn ($sum, $r) => $sum === null || (($r['bytes'] ?? null) === null && empty($r['purging'])) ? null : $sum + (int) ($r['bytes'] ?? 0), 0);
        $GLOBALS['clState'] = $state;
        clWrite($state);
    }
    return $gone;
}

/** A new run folder in a trash root (created on the same filesystem as what goes in) */
function clRunCreate(string $root): array
{
    if (is_link($root) || is_link(dirname($root))) {
        throw new Problem('cleanup_trash_failed', ['path' => $root]);      // a link would lead the rename elsewhere
    }
    if (!is_dir($root)) {
        if (!@mkdir($root, 0775)) {
            throw new Problem('cleanup_trash_failed', ['path' => $root]);
        }
        @lchown($root, FILE_UID);
        @lchgrp($root, FILE_GID);
    }
    $stamp = date('Ymd-His');
    for ($i = 2; file_exists("$root/$stamp") || file_exists("$root/$stamp.purging"); $i++) {
        $stamp = date('Ymd-His') . "-$i";
    }
    if (!@mkdir("$root/$stamp", 0775)) {
        throw new Problem('cleanup_trash_failed', ['path' => "$root/$stamp"]);
    }
    @lchown("$root/$stamp", FILE_UID);
    @lchgrp("$root/$stamp", FILE_GID);
    return ['root' => $root, 'path' => "$root/$stamp", 'stamp' => $stamp, 'time' => time(), 'items' => []];
}

function clManifestWrite(array $run): void
{
    writeAtomic($run['path'] . '/manifest.json', json_encode([
        'written_by' => 'Unraid Secretary Office (Ms. Dustdevil)',
        'note'       => 'Put back by renaming each "as" (relative to this folder) to "from".',
        'version'    => 1,
        'time'       => $run['time'],
        'host'       => hostname(),
        'items'      => $run['items'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

/** Removes a run folder that holds nothing any more (and its trash root, if empty) */
function clRunTidy(string $path, string $root): void
{
    foreach (array_merge(glob("$path/strays/*", GLOB_ONLYDIR) ?: [], glob("$path/icons/*", GLOB_ONLYDIR) ?: [], glob("$path/restore/*", GLOB_ONLYDIR) ?: [],
                         glob("$path/packages/*", GLOB_ONLYDIR) ?: []) as $d) {
        @rmdir($d);
    }
    foreach (array_keys(CL_KINDS) as $dir) {
        @rmdir("$path/$dir");
    }
    $left = array_diff(@scandir($path) ?: [], ['.', '..', 'manifest.json']);
    if (!$left) {
        @unlink("$path/manifest.json");
        @rmdir($path);
    }
    @rmdir($root);
}

// ===================================================================== actions

/**
 * Does somebody hold the engine's lock — a backup, a check, a dry run, the setup's plan or one of
 * Mr. Restori's restores? Only /proc/locks (and the holder's note while it is held): cheap.
 */
function clBackupBusy(): bool
{
    return backupLockHolder() !== null;
}

/**
 * What holds the engine's lock, for her words (K27: a drill is no backup): backup, drill (Mr. Restori practises), restore,
 * convert (he makes a folder a dataset, or back), work (a check, a dry run, the setup, one she can't name) - null: nobody
 */
function clBusyWhat(?array $holder): ?string
{
    return match (true) {
        $holder === null                => null,
        $holder['holder'] === 'restore' => ['drill' => 'drill', 'make_dataset' => 'convert', 'make_folder' => 'convert'][$holder['mode'] ?? ''] ?? 'restore',
        $holder['holder'] === 'backup'  => 'backup',
        default                         => 'work',
    };
}

/**
 * Keeps her state's backup_running fresh between tours: every few seconds from tick a look at the
 * engine's lock; when it changed, the state file gets the new value (nothing else is read anew) — so
 * her buttons come back once a run is over, not at her next tour. Likewise restore_running, and
 * restore_newer: Mr. Restori finished something after her last look (clRestoreNewer()).
 */
function clBackupFlagTick(): void
{
    static $at = 0;
    $state = &$GLOBALS['clState'];
    if (!is_array($state) || time() - $at < CL_LOCK_LOOK) {
        return;
    }
    $at = time();
    $holder = backupLockHolder();
    $flags = ['backup_running' => $holder !== null, 'busy_what' => clBusyWhat($holder), 'restore_running' => ($holder['holder'] ?? '') === 'restore',
              'restore_newer' => clRestoreNewer($state['looked'] ?? null, $holder !== null)];
    $changed = false;
    foreach ($flags as $k => $v) {
        if (($state[$k] ?? null) !== $v) {
            $state[$k] = $v;
            $changed = true;
        }
    }
    if ($changed) {
        clWrite($state);           // nothing else is read anew
    }
}

function clRestoreJobFile(): string
{
    return $GLOBALS['clRestoreJob'] ?? DATA_DIR . '/restore-job.json';
}

/**
 * Mr. Restori finished a restore (or a «Put back») after her last look: the time his job file was last written (he
 * writes it at every step and at the end), else null — then her page looks again by itself when it opens, so his
 * leftovers show without a «Tour». A stat only; nothing while the engine's lock is held (his restore still going).
 */
function clRestoreNewer(?int $looked, bool $busy): ?int
{
    if ($busy || $looked === null) {
        return null;
    }
    clearstatcache(true, clRestoreJobFile());
    $t = (int) (@filemtime(clRestoreJobFile()) ?: 0);
    return $t > $looked ? $t : null;
}

/** No changes while a backup runs (it may be reading what would move) or Mr. Restori restores (he may be putting it back) */
function clGuard(array $state): void
{
    $what = clBusyWhat(backupLockHolder());
    if (in_array($what, ['restore', 'drill', 'convert'], true)) {
        throw new Problem("cleanup_{$what}_running");
    }
    if ($state['backup_running'] ?? false) {
        throw new Problem(($what ?? $state['busy_what'] ?? '') === 'work' ? 'cleanup_work_running' : 'cleanup_backup_running');
    }
}

/** @return array<string, array> the state's entries by id */
function clIndex(array $state): array
{
    $all = [];
    foreach (array_merge($state['templates']['list'], $state['stacks']['list'], $state['scripts']['list'], $state['flash']['list'] ?? []) as $e) {
        $all[$e['id']] = $e;
    }
    foreach (array_merge($state['appdata']['list'], $state['vms']['list'], $state['leftovers']['list'] ?? [], $state['partners']['list'] ?? []) as $f) {
        $all[$f['id']] = $f;
    }
    return $all;
}

/**
 * May this entry go into the storeroom? Throws what the page says: why it can't now (`why`), and «still in use» — for a
 * stack in use or Mr. Restori's way back only without `force` (the page's «anyway»), for what CL_IN_USE_LOCKED names
 * always (2026-10-12: what something still needs can't be chosen at all — a stale page sending `force` changes nothing).
 */
function clParkCheck(array $e, bool $force): void
{
    $p = ['name' => clLabel($e)];
    if ($e['why'] !== null) {
        throw match ($e['why']) {
            'docker_down'   => new Problem('cleanup_docker_down', $p),
            'asleep'        => new Problem('cleanup_asleep', $p),
            'no_compose'    => new Problem('cleanup_no_compose', $p),
            'dataset'       => new Problem('cleanup_dataset', $p),
            'own_fs'        => new Problem('cleanup_own_fs', $p),
            'checking'      => new Problem('cleanup_checking', $p),
            'flash_partial' => new Problem('cleanup_flash_partial', $p),
            'vm_off'        => new Problem('cleanup_vm_off', $p),
            'in_unraid'     => new Problem('cleanup_in_unraid', $p),
            'vm_left'       => new Problem('cleanup_vm_left', $p + ['left' => implode(', ', array_map(fn ($x) => $x['zfs'] ?? $x['file'] ?? '', $e['left'] ?? []))]),
            'vm_unsure'     => new Problem('cleanup_vm_unsure', $p),
            'running'       => new Problem('cleanup_running', $p),
            'scheduled'     => new Problem('cleanup_scheduled', $p),
            'measuring'     => new Problem('cleanup_measuring', $p),
            'transfer'      => new Problem('cleanup_partner_transfer', $p),
            'share_known'   => new Problem('cleanup_share_known', $p),
            'shares_unknown' => new Problem('cleanup_shares_unknown', $p),
            'office'        => new Problem('cleanup_kept_office', $p),
            'backup_place'  => new Problem('cleanup_kept_backup_place', $p),
            'partner_held'  => new Problem('cleanup_kept_partner_held', $p),
            'pulled'        => new Problem('cleanup_pulled', $p),
            'skipped'       => new Problem('cleanup_skipped', $p),
            default         => new Problem('cleanup_measure_first', $p),
        };
    }
    if ($e['force'] && (!$force || in_array($e['kind'], CL_IN_USE_LOCKED, true))) {
        throw new Problem('cleanup_in_use', $p);      // still needed: never parked, not even with `force` (a stale page)
    }
}

/**
 * Puts templates, stacks or appdata folders into the trash. $zfsOk: the page showed what zfs rename does with the
 * chosen appdata and domains datasets (clZfsPreview()) and the user ticked it — without it none of those is touched.
 */
function clPark(array $ids, bool $force, bool $zfsOk = false): array
{
    $state = clScan(false, false);
    clGuard($state);
    $all = clIndex($state);
    $todo = [];
    foreach ($ids as $id) {
        $e = $all[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
        clParkCheck($e, $force);
        $todo[] = $e;
    }
    foreach ($zfsOk ? [] : $todo as $e) {
        if (in_array($e['kind'], CL_ZFS_CONFIRM, true) && array_filter($e['parts'] ?? [], fn ($p) => !empty($p['dataset']))) {
            throw new Problem('cleanup_zfs_confirm', ['name' => clLabel($e)]);
        }
    }

    $runs = [];
    $results = [];
    $run = function (string $root) use (&$runs): string {
        $runs[$root] ??= clRunCreate($root);
        return $root;
    };
    foreach ($todo as $e) {
        try {
            if ($e['kind'] === 'template') {
                $r = $run(CL_FLASH . '/' . CL_TRASH);
                $as = 'templates/' . $e['file'];
                clMove($e['path'], $runs[$r]['path'] . "/$as");
                $runs[$r]['items'][] = ['kind' => 'template', 'name' => $e['file'], 'label' => $e['name'], 'from' => $e['path'], 'as' => $as,
                                        'image' => $e['image']];
            } elseif ($e['kind'] === 'stack') {
                if ($e['containers']) {
                    [$exit, , $err] = houseDocker(array_merge(clComposeArgs($e), ['down']), 180);      // a silent Docker: refused at once (B15)
                    if ($exit !== 0) {
                        throw new Problem('cleanup_down_failed', ['name' => $e['folder'], 'detail' => trim(substr($err, -300))]);
                    }
                }
                $root = $state['stacks']['root'];
                $r = $run(under($root, '/boot') ? CL_FLASH . '/' . CL_TRASH : dirname($root) . '/' . CL_TRASH);
                $as = 'compose/' . $e['folder'];
                clMove($e['dir'], $runs[$r]['path'] . "/$as");
                $runs[$r]['items'][] = ['kind' => 'stack', 'name' => $e['folder'], 'label' => $e['name'], 'from' => $e['dir'], 'as' => $as,
                                        'project' => $e['project'], 'indirect' => $e['indirect'], 'was_running' => count($e['containers']),
                                        'volumes' => $e['volumes'], 'images' => array_column($e['images'], 'ref')];
            } elseif ($e['kind'] === 'userscript') {
                $r = $run(CL_FLASH . '/' . CL_TRASH);
                $as = 'userscripts/' . $e['folder'];
                clMove($e['dir'], $runs[$r]['path'] . "/$as");
                $runs[$r]['items'][] = ['kind' => 'userscript', 'name' => $e['folder'], 'label' => $e['name'], 'from' => $e['dir'], 'as' => $as];
            } elseif ($e['kind'] === 'sharecfg') {
                // a share's settings file whose share is gone: into the flash's storeroom as shares/<name>.cfg (the look just
                // made decided — Unraid knowing the share or the array stopped is a `why` above, never put away)
                $r = $run(dirname($e['path'], 2) . '/' . CL_TRASH);
                $as = 'shares/' . basename($e['path']);
                clMove($e['path'], $runs[$r]['path'] . "/$as");
                $runs[$r]['items'][] = ['kind' => 'sharecfg', 'name' => basename($e['path']), 'label' => $e['name'], 'from' => $e['path'], 'as' => $as,
                                        'bytes' => $e['bytes']];
            } elseif ($e['kind'] === 'stray') {
                $r = $run(clStrayTrash($e['path']));
                $as = clStrayAs($e['path']);
                clMove($e['path'], $runs[$r]['path'] . "/$as");
                $runs[$r]['items'][] = ['kind' => 'stray', 'name' => $e['file'], 'label' => $e['name'], 'from' => $e['path'], 'as' => $as];
            } elseif ($e['kind'] === 'leftover') {
                // Mr. Restori's: each part into the storeroom on its own filesystem, a dataset next to it (zfs rename)
                foreach ($e['parts'] as $p) {
                    $r = $run($p['trash']);
                    if ($p['dataset']) {
                        $to = dirname($p['dataset']) . '/' . CL_TRASH . '-' . $runs[$r]['stamp'] . '-' . basename($p['dataset']);
                        clZfsRename($p['dataset'], $to, $p['path']);
                        $as = "@$to";
                    } else {
                        $as = 'restore/' . substr(md5(dirname($p['path'])), 0, 8) . '/' . basename($p['path']);
                        clMove($p['path'], $runs[$r]['path'] . "/$as");
                    }
                    $runs[$r]['items'][] = ['kind' => 'leftover', 'name' => $e['name'], 'label' => $e['restore']['id'], 'from' => $p['path'],
                                            'as' => $as, 'dataset' => $p['dataset'], 'bytes' => $p['bytes']];
                    clManifestWrite($runs[$r]);
                }
            } elseif ($e['kind'] === 'partner' && isset($e['unit'])) {
                // a unit of a pair of today the agreement no longer names: renamed into the partners' place on its pool (out
                // of the pair's dataset, where the door would meet it) — never while a transfer of the door names it
                $d = partnerLookDataset($e['dataset']);
                if ($d === null || $d['trash'] || $d['id'] !== $e['name'] || $d['unit'] === null || clPartnerUnitOf($d['unit']) !== $e['unit']) {
                    throw new Problem('unknown_target', ['target' => $e['id']]);
                }
                if (clPartnerUnitBusy(partnerLookDoors(clPartnerRunDir()), $e['name'], $e['unit'], $e['dataset'])) {
                    throw new Problem('cleanup_partner_transfer', ['name' => clLabel($e)]);
                }
                $r = $run(CL_FLASH . '/' . CL_TRASH);
                $to = $d['pool'] . '/' . PARTNER_PARENT . '/' . CL_TRASH . '-' . $runs[$r]['stamp'] . '-' . $d['unit'] . '-' . $e['name'];
                clZfsRename($e['dataset'], $to, '');
                $runs[$r]['items'][] = ['kind' => 'partner', 'name' => clLabel($e), 'label' => $e['pool'], 'from' => '/mnt/' . $e['dataset'],
                                        'as' => "@$to", 'dataset' => $e['dataset'], 'bytes' => $e['bytes'], 'units' => $e['units'], 'unit' => $e['unit']];
                clManifestWrite($runs[$r]);
            } elseif ($e['kind'] === 'partner') {
                // what an ended partnership left: the pair's dataset renamed next to it (zfs rename, its units and snapshots
                // along) — never while the door receives for that pair; the run's manifest goes into the storeroom on the flash
                if (in_array($e['name'], array_column(partnerLookDoors(clPartnerRunDir()), 'pair'), true)) {
                    throw new Problem('cleanup_partner_transfer', ['name' => $e['name']]);
                }
                $r = $run(CL_FLASH . '/' . CL_TRASH);
                $to = dirname($e['dataset']) . '/' . CL_TRASH . '-' . $runs[$r]['stamp'] . '-' . basename($e['dataset']);
                clZfsRename($e['dataset'], $to, '');
                $runs[$r]['items'][] = ['kind' => 'partner', 'name' => $e['name'], 'label' => $e['pool'], 'from' => '/mnt/' . $e['dataset'],
                                        'as' => "@$to", 'dataset' => $e['dataset'], 'bytes' => $e['bytes'], 'units' => $e['units']];
                clManifestWrite($runs[$r]);
            } elseif (in_array($e['kind'], ['nvram', 'tpm', 'snapshotdb'], true)) {
                $r = $run(CL_LIBVIRT . '/' . CL_TRASH);
                $as = $e['kind'] . '/' . $e['name'];
                clMove($e['path'], $runs[$r]['path'] . "/$as");
                $runs[$r]['items'][] = ['kind' => $e['kind'], 'name' => $e['name'], 'label' => $e['uuid'] ?? '', 'from' => $e['path'], 'as' => $as,
                                        'bytes' => $e['bytes']];
            } else {
                // appdata and domains folders, disk images: each part on its own pool or disk
                $dir = array_search($e['kind'], CL_KINDS, true);
                foreach ($e['parts'] as $p) {
                    $r = $run(dirname($p['path']) . '/' . CL_TRASH);
                    if ($p['dataset']) {
                        // a dataset can't go into a folder: it is renamed next to the trash, its manifest entry says so ("@")
                        $to = dirname($p['dataset']) . '/' . CL_TRASH . '-' . $runs[$r]['stamp'] . '-' . basename($p['dataset']);
                        clZfsRename($p['dataset'], $to, $p['path']);
                        $as = "@$to";
                    } else {
                        $as = "$dir/" . $e['name'];
                        clMove($p['path'], $runs[$r]['path'] . "/$as");
                    }
                    $runs[$r]['items'][] = ['kind' => $e['kind'], 'name' => $e['name'], 'label' => $p['root'], 'from' => $p['path'], 'as' => $as,
                                            'dataset' => $p['dataset'], 'bytes' => $p['bytes']];
                    clManifestWrite($runs[$r]);
                }
            }
            foreach ($runs as $x) {
                if ($x['items']) {
                    clManifestWrite($x);
                }
            }
            $results[] = ['id' => $e['id'], 'ok' => true];
            logLine("Dustdevil put away {$e['id']}" . ($e['force'] ? ' (was still in use)' : ''));
        } catch (Problem $p) {
            $results[] = ['id' => $e['id'], 'ok' => false, 'error' => $p->toArray()];
            logLine("Dustdevil could not put away {$e['id']}: " . $p->getMessage());
        }
    }
    foreach ($runs as $x) {
        if (!$x['items']) {
            clRunTidy($x['path'], $x['root']);
        }
    }
    return ['ok' => true, 'results' => $results, 'state' => clScan()];
}

/** Where a stray template goes in a run: strays from different folders may have the same name */
function clStrayAs(string $path): string
{
    return 'strays/' . substr(md5(dirname($path)), 0, 8) . '/' . basename($path);
}

/**
 * Takes a stray template over into Unraid's folder: a version already there
 * goes into the storeroom first, the stray is copied in (a few KB — across
 * filesystems), then the stray itself goes into the storeroom where it lies.
 * All of it can be put back.
 */
function clInstall(string $id): array
{
    $state = clScan(false, false);
    clGuard($state);
    $e = clIndex($state)[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
    if ($e['kind'] !== 'stray' || !in_array($e['loc'], ['only_here', 'newer'], true)) {
        throw new Problem('cleanup_not_needed', ['name' => $e['file'] ?? $id]);
    }
    $target = CL_TEMPLATES . '/' . $e['file'];
    $runs = [];
    $replaced = false;
    try {
        if (file_exists($target)) {
            $runs['flash'] = clRunCreate(CL_FLASH . '/' . CL_TRASH);
            clMove($target, $runs['flash']['path'] . '/templates/' . $e['file']);
            $replaced = true;
            $runs['flash']['items'][] = ['kind' => 'template', 'name' => $e['file'], 'label' => $e['name'], 'from' => $target, 'as' => 'templates/' . $e['file']];
            clManifestWrite($runs['flash']);
        }
        $tmp = CL_TEMPLATES . '/.' . $e['file'] . '.' . getmypid() . '.tmp';
        if (!@copy($e['path'], $tmp) || !@rename($tmp, $target)) {
            @unlink($tmp);
            if ($replaced && @rename($runs['flash']['path'] . '/templates/' . $e['file'], $target)) {
                $runs['flash']['items'] = [];        // put back as it was
            }
            throw new Problem('cleanup_copy_failed', ['path' => $e['path']]);
        }
        $root = clStrayTrash($e['path']);
        $key = $root === CL_FLASH . '/' . CL_TRASH ? 'flash' : 'share';
        $runs[$key] ??= clRunCreate($root);
        $as = clStrayAs($e['path']);
        clMove($e['path'], $runs[$key]['path'] . "/$as");
        $runs[$key]['items'][] = ['kind' => 'stray', 'name' => $e['file'], 'label' => $e['name'], 'from' => $e['path'], 'as' => $as];
        clManifestWrite($runs[$key]);
        logLine("Dustdevil took over {$e['path']} into Unraid's templates" . ($replaced ? ' (the older one is in the storeroom)' : ''));
    } finally {
        foreach ($runs as $x) {
            if (!$x['items']) {
                clRunTidy($x['path'], $x['root']);
            }
        }
    }
    return ['ok' => true, 'replaced' => $replaced, 'state' => clScan()];
}

/** What the user calls it: the template's file, the stack's folder, the name */
function clLabel(array $e): string
{
    return match (true) {
        in_array($e['kind'], ['template', 'stray'], true) => $e['file'],
        in_array($e['kind'], ['stack', 'userscript'], true) => $e['folder'],
        $e['kind'] === 'partner' && isset($e['unit']) => "{$e['unit']} · " . ($e['pair_name'] ?? $e['name']),
        default    => $e['name'],
    };
}

/**
 * Before her zfs rename: every mount of the dataset's snapshots (and of those inside it) down — zfsRenameFree(), the
 * OpenZFS 2.4.4 panic; what still holds one refuses it, saying who (`rename_held_container`, `rename_held`)
 */
function clZfsRenameFree(string $ds): void
{
    if ($left = zfsRenameFree($ds, 'Ms. Dustdevil')) {
        $held = zfsRenameHeld($ds, $left);
        throw new Problem($held['key'], $held['params']);
    }
}

/** zfs rename (its snapshots go along); the empty folder ZFS may leave at the old mountpoint goes too */
function clZfsRename(string $from, string $to, string $oldPath): void
{
    clZfsRenameFree($from);
    [$exit, , $err] = run(['zfs', 'rename', $from, $to], 120);
    if ($exit !== 0) {
        throw new Problem('cleanup_move_failed', ['path' => $from, 'detail' => trim($err)]);
    }
    if ($oldPath !== '' && is_dir($oldPath) && !array_diff(@scandir($oldPath) ?: [], ['.', '..'])) {
        @rmdir($oldPath);
    }
}

/** Rename only — the trash is on the same filesystem; anything else is refused, never copied */
function clMove(string $from, string $to): void
{
    if (file_exists($to)) {
        throw new Problem('cleanup_target_exists', ['path' => $to]);
    }
    $dir = dirname($to);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0775, true)) {
            throw new Problem('cleanup_trash_failed', ['path' => $dir]);
        }
        foreach ([$dir, dirname($dir)] as $d) {           // like the run folder: nobody:users
            @lchown($d, FILE_UID);
            @lchgrp($d, FILE_GID);
        }
    }
    if (!@rename($from, $to)) {
        @rmdir($dir);
        $err = error_get_last()['message'] ?? '';
        throw new Problem('cleanup_move_failed', ['path' => $from, 'detail' => preg_replace('/^rename\([^)]*\):\s*/', '', $err)]);
    }
}

/** Puts things from the trash back where they came from */
function clRestore(array $ids): array
{
    $state = clScan(false, false);
    clGuard($state);
    $items = [];
    foreach ($state['trash']['runs'] as $run) {
        foreach ($run['items'] as $it) {
            $items[$it['id']] = ['run' => $run, 'item' => $it];
        }
    }
    $results = [];
    foreach ($ids as $id) {
        $x = $items[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
        $run = $x['run'];
        $it = $x['item'];
        if ($run['legacy'] || $run['purging'] || !$it['from'] || !$it['present']) {
            throw new Problem('cleanup_no_way_back', ['name' => $it['name']]);
        }
        if ($it['kind'] === 'volume') {
            // a Docker volume: created anew with its record and its copy copied back — never over one of that name
            try {
                clVolumeBack(bin('docker') ?? throw new Problem('cleanup_docker_down', ['name' => $it['name']]), $run, $it);
                clRestoreForget($run, $it);
                $results[] = ['id' => $id, 'ok' => true, 'kind' => 'volume'];
                logLine("Dustdevil put back Docker's volume {$it['name']}");
            } catch (Problem $p) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => $p->toArray()];
            }
            continue;
        }
        // only to where such a thing belongs — a manifest is a file anybody with root could edit
        $home = match ($it['kind']) {
            'template'   => CL_TEMPLATES,
            'stack'      => $state['stacks']['root'],
            'nvram'      => CL_LIBVIRT . '/qemu/nvram',
            'tpm'        => CL_LIBVIRT . '/qemu/swtpm/tpm-states',
            'snapshotdb' => CL_LIBVIRT . '/qemu/snapshotdb',
            'userscript' => CL_US_SCRIPTS,
            'sharecfg'   => clShareCfgDir(),
            'leftover'   => clLeftoverHome($it['from'], $run['root']),
            'package'    => clPackageHome($it['from'], $run['root']),
            'partner'    => clPartnerHome($it),
            'icon'       => clIconHome($it['from'], $state['stacks']['root']),
            'stray'      => preg_match('#/my-[^/]+\.xml$#', $it['from'])
                            && under($it['from'], under($run['root'], '/boot') ? '/boot' : dirname($run['root'])) ? dirname($it['from']) : '',
            default      => dirname($run['root']),          // appdata, domains, isos: the share on that pool
        };
        $zfs = $it['zfs'];
        $moved = $zfs === null && in_array($it['kind'], ['appdata', 'domain', 'iso'], true) && ($to = clFromMoved($it['from'], $home)) !== $it['from'];
        if ($moved) {
            $it['from'] = $to;          // C-M9: its storeroom went to another pool or disk of the share
        }
        if (dirname($it['from']) !== $home || basename($it['from']) !== basename($zfs !== null ? (string) $it['dataset'] : $it['as'])
            || ($zfs !== null && (!$it['dataset'] || ($it['kind'] === 'partner' ? !clPartnerTrashOk($zfs, $it['dataset']) : dirname($it['dataset']) !== dirname($zfs))))) {
            throw new Problem('cleanup_no_way_back', ['name' => $it['name']]);
        }
        if ($zfs === null && !clRunPathOk($run['path'], $it['as'])) {
            throw new Problem('cleanup_no_way_back', ['name' => $it['name']]);
        }
        if (!empty($it['asleep'])) {
            throw new Problem('cleanup_asleep', ['name' => $it['name']]);         // its pool sleeps: never woken on her own
        }
        // a VM's snapshot list: never back while a VM of that name exists again (it would take over the old entries) — issue #3
        if ($it['kind'] === 'snapshotdb' && snapshotVmExists(basename($it['from']), snapshotVmDomains())) {
            throw new Problem('cleanup_vm_back', ['name' => $it['name']]);
        }
        try {
            if ($zfs !== null && $it['kind'] !== 'partner' && is_dir($it['from']) && !array_diff(@scandir($it['from']) ?: [], ['.', '..'])) {
                @rmdir($it['from']);               // the empty mountpoint folder ZFS left behind
            }
            if (file_exists($it['from']) && $it['kind'] !== 'icon') {        // a picture's file was changed, not moved: it is there
                throw new Problem('cleanup_target_exists', ['path' => $it['from']]);
            }
            if ($moved && ($twin = clShareTwin($it['from'])) !== null) {
                throw new Problem('cleanup_target_exists', ['path' => $twin]);
            }
            // the backup place and its apps/ or vms/ the let-go removed once emptied (BF4): made again inside the share's folder
            // on that pool or disk (which must be there), each as the folder above it is
            if ($it['kind'] === 'package' && !is_dir($home) && !is_link($home)) {
                $place = in_array(basename($home), ['apps', 'vms'], true) ? dirname($home) : $home;
                foreach (array_unique([$place, $home]) as $d) {
                    if (!is_dir($d) && !is_link($d) && is_dir(dirname($d)) && !is_link(dirname($d))
                        && in_array(basename($place), ['backup', 'unraid-backup'], true)) {
                        @mkdir($d, (@fileperms(dirname($d)) ?: 0755) & 0777);
                    }
                }
            }
            if ($it['kind'] !== 'partner' && !is_dir($home)) {
                throw new Problem('cleanup_no_home', ['path' => $home]);
            }
            if ($it['kind'] === 'icon') {
                $entry = [];
                foreach ((array) ((readJson($run['path'] . '/manifest.json') ?? [])['items'] ?? []) as $m) {
                    if (is_array($m) && ($m['as'] ?? null) === $it['as']) {
                        $entry = $m;
                    }
                }
                clIconPutBack($run['path'] . '/' . $it['as'], ['from' => $it['from']] + $entry);
            } elseif ($zfs !== null) {
                clZfsRenameFree($zfs);
                [$exit, , $err] = run(['zfs', 'rename', $zfs, $it['dataset']], 120);
                if ($exit !== 0) {
                    throw new Problem('cleanup_move_failed', ['path' => $it['from'], 'detail' => trim($err)]);
                }
            } elseif (!@rename($run['path'] . '/' . $it['as'], $it['from'])) {
                throw new Problem('cleanup_move_failed', ['path' => $it['from'], 'detail' => error_get_last()['message'] ?? '']);
            }
            clRestoreForget($run, $it);
            if ($it['kind'] === 'stray') {             // back in the list right away, not only after the next search
                $cache = clCache();
                $cache['strays']['paths'] = array_values(array_unique(array_merge($cache['strays']['paths'] ?? [], [$it['from']])));
                clSaveCache($cache);
            }
            $results[] = ['id' => $id, 'ok' => true, 'kind' => $it['kind']];
            logLine("Dustdevil put back {$it['from']}");
        } catch (Problem $p) {
            $results[] = ['id' => $id, 'ok' => false, 'error' => $p->toArray()];
        }
    }
    return ['ok' => true, 'results' => $results, 'state' => clScan()];
}

/**
 * C-M9 (2026-10-19): Ms. Moverelli's run (or Unraid's mover) takes a share's storeroom to another pool or array disk of
 * that share like any folder. What lies in it goes back into the same share where the storeroom lies now — the same
 * /mnt/user path, a rename on its own filesystem. Not while something of that name is at its old place (then the old
 * place is said: «already there»; on another awake part of the share: clShareTwin()). Anything else: $from as it is (the
 * home check refuses what doesn't fit).
 */
function clFromMoved(string $from, string $home): string
{
    $mnt = preg_quote(clMnt(), '#');
    if (preg_match("#^$mnt/([^/]+)/([^/]+)/([^/]+)$#D", $from, $f) && preg_match("#^$mnt/([^/]+)/([^/]+)$#D", $home, $h)
        && $f[2] === $h[2] && $f[1] !== $h[1] && !array_intersect([$f[1], $h[1]], ['user', 'user0', 'disks', 'remotes', 'addons'])
        && !file_exists($from) && !is_link($from)) {
        return "$home/$f[3]";
    }
    return $from;
}

/**
 * The same name in the share on another awake pool or array disk (never through /mnt/user, which would look at sleeping
 * disks too): put back beside it, the share would hold two of that name — null when there is none
 */
function clShareTwin(string $to): ?string
{
    $mnt = preg_quote(clMnt(), '#');
    if (!preg_match("#^$mnt/([^/]+)/([^/]+)/([^/]+)$#D", $to, $t)) {
        return null;
    }
    $ctx = $GLOBALS['clCtx'];
    foreach ($ctx['roots'] as $name => $_) {
        $there = clMnt() . "/$name/$t[2]/$t[3]";
        if ((string) $name !== $t[1] && !clPoolAsleep((string) $name, $ctx['asleep']) && (file_exists($there) || is_link($there))) {
            return $there;
        }
    }
    return null;
}

/** What was put back leaves the run's manifest; a run with nothing left goes */
function clRestoreForget(array $run, array $it): void
{
    $manifest = readJson($run['path'] . '/manifest.json') ?? [];
    $left = array_values(array_filter((array) ($manifest['items'] ?? []), fn ($m) => ($m['as'] ?? null) !== $it['as']));
    if ($left) {
        clManifestWrite(['path' => $run['path'], 'time' => (int) ($manifest['time'] ?? $run['time']), 'items' => $left]);
    } else {
        clRunTidy($run['path'], $run['root']);
    }
    clForgetSize($run['path']);
}

/**
 * A run emptied for good (its purge job ended, its folder gone): out of her last look, so the state clJobsTick() writes next
 * lists her storeroom as it is on disk. No look follows a purge (the tick stays cheap) — without this the run stayed «being
 * emptied» until her next tour, wherever it lay (a pool, the flash; left out or not). $path: the run's «<stamp>.purging».
 */
function clTrashEmptied(string $path): void
{
    if (isset($GLOBALS['clRaw']['trash']) && is_array($GLOBALS['clRaw']['trash'])) {
        $GLOBALS['clRaw']['trash'] = array_values(array_filter($GLOBALS['clRaw']['trash'], fn ($run) => ($run['path'] ?? null) !== $path));
    }
}

/**
 * Empties trash runs for good (in the background); for stacks also their images, if asked — and their named volumes,
 * which go into the storeroom beside Docker's data first (copied, like the Docker room's), where Docker allows it
 */
function clPurge(array $ids, bool $volumes, bool $images): array
{
    $state = clScan(false, false);
    clGuard($state);
    $runs = [];
    foreach ($state['trash']['runs'] as $run) {
        $runs[$run['id']] = $run;
    }
    $todo = [];
    foreach ($ids as $id) {
        $run = $runs[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
        if (!$run['purging']) {
            $todo[] = $run;
        }
    }
    $results = [];
    $docker = bin('docker');
    $known = $GLOBALS['clRaw']['docker'] ?? ['volumes' => [], 'images' => [], 'containers' => []];
    $volumeUsers = [];
    foreach ($known['containers'] ?? [] as $c) {
        foreach ($c['volumes'] as $v) {
            $volumeUsers[$v] = true;
        }
    }
    $imagesGone = false;
    $volumeRun = null;                          // the storeroom's run for the stacks' volumes, made with the first one
    $place = $volumes ? clVolumePlace() : null;
    foreach ($todo as $run) {
        $done = ['id' => $run['id'], 'ok' => true, 'volumes' => [], 'images' => []];
        // datasets of the run first (with their snapshots); the run's folder only when they are gone
        foreach ($run['items'] as $it) {
            if (!empty($it['asleep'])) {
                $results[] = ['id' => $run['id'], 'ok' => false, 'error' => ['key' => 'cleanup_asleep', 'params' => ['name' => $it['name']]]];
                continue 2;                            // its pool sleeps: emptied once it is awake
            }
        }
        foreach ($run['items'] as $it) {
            if ($it['zfs'] !== null && $it['present'] && clTrashDataset(basename($it['zfs']))) {
                [$exit, , $err] = run(['zfs', 'destroy', '-r', $it['zfs']], 600);
                if ($exit !== 0) {
                    $results[] = ['id' => $run['id'], 'ok' => false, 'error' => ['key' => 'cleanup_destroy_failed', 'params' => ['name' => $it['zfs'], 'detail' => trim($err)]]];
                    continue 2;
                }
                logLine("Dustdevil destroyed {$it['zfs']}");
            }
        }
        if (!@rename($run['path'], $run['path'] . '.purging')) {
            $results[] = ['id' => $run['id'], 'ok' => false, 'error' => ['key' => 'cleanup_move_failed', 'params' => ['path' => $run['path'], 'detail' => '']]];
            continue;
        }
        $size = clCache()['sizes'][$run['path']] ?? null;          // her measurement of it, for the Night Watchman
        clForgetSize($run['path']);
        clPurgeJob($run['path'] . '.purging', $size && empty($size['error']) && empty($size['partial']) ? (int) $size['bytes'] : null);
        logLine("Dustdevil empties {$run['path']}");
        // what the stacks in it left in Docker — docker refuses what a container still uses
        foreach ($run['items'] as $it) {
            if ($it['kind'] !== 'stack' || !$docker) {
                continue;
            }
            foreach ($volumes ? $it['volumes'] : [] as $v) {
                $done['volumes'][] = match (true) {
                    !isset($known['volumes'][$v]) => ['name' => $v, 'ok' => true, 'absent' => true],
                    isset($volumeUsers[$v])       => ['name' => $v, 'ok' => false, 'error' => ['key' => 'cleanup_in_use', 'params' => ['name' => $v]]],
                    default                       => ['name' => $v] + clVolumeAway($docker, $v, $volumeRun, $place),
                };
            }
            foreach ($images ? $it['images'] : [] as $i) {
                if (($known['images'][clNormImage($i)]['id'] ?? null) === null) {
                    $done['images'][] = ['name' => $i, 'ok' => true, 'absent' => true];
                    continue;
                }
                $ok = houseDocker(['image', 'rm', $i], 120, $docker)[0] === 0;
                $done['images'][] = ['name' => $i, 'ok' => $ok];
                $imagesGone = $imagesGone || $ok;
            }
        }
        $results[] = $done;
    }
    if ($volumeRun !== null && !$volumeRun['items']) {
        clRunTidy($volumeRun['path'], $volumeRun['root']);
    }
    if ($imagesGone) {
        clImagesGone();
    }
    return ['ok' => true, 'results' => $results, 'state' => clScan(ask: $imagesGone ? 'click' : '')];
}

/**
 * Docker's leftovers can't be renamed into the storeroom: a volume of the local driver is copied into it first
 * (clVolumeAway()); images, the build cache and volumes that can't be copied are removed for good — never forced.
 * The build cache comes last and goes in the background: what the images beside it held is its own by then
 */
function clRemove(array $ids): array
{
    $state = clScan(false, false);
    clGuard($state);
    $all = [];
    foreach ($state['docker']['list'] as $e) {
        $all[$e['id']] = $e;
    }
    $todo = [];
    foreach ($ids as $id) {
        $e = $all[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
        if ($e['category'] === 'used') {
            throw new Problem('cleanup_in_use', ['name' => $e['name']]);
        }
        if ($e['kind'] === 'cache' && $e['why'] === 'cache_running') {
            throw new Problem('cleanup_cache_running');
        }
        $todo[] = $e;
    }
    usort($todo, fn ($a, $b) => ($a['kind'] === 'cache') <=> ($b['kind'] === 'cache'));
    $results = [];
    $imagesGone = false;
    // what a drill left goes through his sweeper (the same look and removal as his own, by the ids he listed)
    $drill = array_values(array_filter($todo, fn ($e) => $e['kind'] === 'drill'));
    $todo = array_values(array_filter($todo, fn ($e) => $e['kind'] !== 'drill'));
    if ($drill) {
        $gone = function_exists('drillSweep') ? drillSweep(drillRunning()['id'] ?? null, true, array_column($drill, 'id')) : [];
        foreach ($drill as $e) {
            $ok = in_array($e['id'], $gone, true);
            $results[] = $ok ? ['id' => $e['id'], 'ok' => true]
                : ['id' => $e['id'], 'ok' => false, 'error' => ['key' => 'cleanup_drill_failed', 'params' => ['name' => $e['name']]]];
            if ($ok) {
                logLine("Dustdevil removed what drill {$e['drill']} left: {$e['name']}");
            }
        }
    }
    $docker = $todo ? (bin('docker') ?? throw new Problem('cleanup_docker_down', ['name' => $todo[0]['name'] ?? ''])) : '';
    $volumeRun = null;
    $place = array_filter($todo, fn ($e) => $e['kind'] === 'volume') ? clVolumePlace() : null;
    foreach ($todo as $e) {
        if ($e['kind'] === 'volume') {
            $results[] = ['id' => $e['id']] + clVolumeAway($docker, $e['name'], $volumeRun, $place);
            continue;
        }
        if ($e['kind'] === 'cache') {
            $results[] = ['id' => $e['id']] + clPruneBegin($imagesGone);
            continue;
        }
        // a tagged image goes by its tags (removing the id would refuse while it has several), a dangling one by its id
        [$exit, , $err] = houseDocker(array_merge(['image', 'rm'], $e['refs'] ?: [$e['image_id']]), 300, $docker);      // a silent Docker: refused at once (B15)
        if ($exit === 0) {
            $imagesGone = true;
            $results[] = ['id' => $e['id'], 'ok' => true];
            logLine("Dustdevil removed Docker's {$e['kind']} {$e['name']}" . ($e['bytes'] ? ' (' . clHuman($e['bytes']) . ')' : ''));
        } else {
            $results[] = ['id' => $e['id'], 'ok' => false,
                          'error' => ['key' => 'cleanup_docker_failed', 'params' => ['name' => $e['name'], 'detail' => trim(substr($err, -300))]]];
        }
    }
    if ($volumeRun !== null && !$volumeRun['items']) {
        clRunTidy($volumeRun['path'], $volumeRun['root']);
    }
    if ($imagesGone) {
        clImagesGone();
    }
    return ['ok' => true, 'results' => $results, 'state' => clScan(ask: $imagesGone ? 'click' : '')];
}

// --------------------------------------------------------------------- Docker's build cache

/** What Docker last said about its build cache, or null: never asked (2.1.0's record too — it wrote 0 when Docker gave no answer) */
function clBuildKnown(array $cache): ?array
{
    $b = $cache['build'] ?? null;
    return is_array($b) && is_int($b['offered'] ?? null) ? $b : null;
}

/** Why the build cache can't be chosen: it is being cleared, a build uses it, or images hold all of it — null: something can go */
function clBuildWhy(?array $b, ?array $run): ?string
{
    return match (true) {
        $run !== null                  => 'cache_running',
        ($b['reclaimable'] ?? 0) > 0   => null,
        ($b['in_use'] ?? 0) > 0        => 'cache_in_use',
        ($b['shared'] ?? 0) > 0        => 'cache_shared',
        default                        => 'cache_kept',
    };
}

/**
 * Her page's words about the build cache: what Docker said and when, that it gave no answer (`fail` — what it said before
 * stays, with its age), a clearing that runs (`run`), how the last one ended (`last`), and whether images were removed
 * since (`images_gone`): their space comes free only with the build cache.
 */
function clBuildState(array $cache): array
{
    $b = clBuildKnown($cache);
    $run = clPruneRun();
    return ['at' => $b['at'] ?? null, 'size' => $b['size'] ?? null, 'reclaimable' => $b['reclaimable'] ?? null, 'count' => $b['count'] ?? null,
            'shared' => $b['shared'] ?? null, 'fail' => $cache['build_fail'] ?? null, 'run' => $run, 'last' => $cache['prune_last'] ?? null,
            'images_gone' => $run === null && ($b['reclaimable'] ?? 0) > 0 ? $cache['images_gone'] ?? null : null];
}

/**
 * Asks Docker about its build cache (lib/dockerdisk.php) — one question at a time (the agent does one thing after the
 * other), none while it is being cleared. $click: someone asked for it, or something was just removed. Without it (her page
 * opened or renewed) a Docker that gave no answer before is not asked again: that needs a click (2026-12-31).
 */
function clBuildAsk(bool $click, int $wait = HOUSE_DOCKER_WAIT): void
{
    $cache = clCache();
    if (clPruneRun() !== null || houseDockerSilent() || (!$click && !empty($cache['build_fail']))) {
        return;
    }
    $r = dockerDiskAsk('cache', $wait);
    if ($r['ok']) {
        $cache['build'] = ['at' => time()] + $r['data'];
        unset($cache['build_fail']);
        if ($r['data']['reclaimable'] === 0) {
            unset($cache['images_gone']);
        }
    } else {
        $cache['build_fail'] = ['at' => time(), 'why' => $r['why']];
        logLine('Dustdevil asked Docker about its build cache: ' . ($r['why'] === 'slow' ? 'no answer in time' : 'an answer she can\'t read') . ' - asked again only on a click');
    }
    clSaveCache($cache);
}

/** Images were removed: their layers stay while the build cache holds them (her page says so) */
function clImagesGone(): void
{
    $cache = clCache();
    $cache['images_gone'] = time();
    clSaveCache($cache);
}

/** A process by its pid and start time (/proc: a pid used again has another one) — null: gone */
function clProcStart(int $pid): ?int
{
    $stat = $pid > 1 ? (string) @file_get_contents("/proc/$pid/stat") : '';
    $f = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));       // after the name: field 3 is the state
    return ($f[0] ?? 'Z') !== 'Z' && ctype_digit($f[19] ?? '') ? (int) $f[19] : null;
}

/** The clearing of the build cache that waits or runs: {since, count, bytes} — also one an earlier agent started; null: none */
function clPruneRun(): ?array
{
    $jobs = $GLOBALS['clJobs'];
    $job = $jobs['running']['prune:cache'] ?? $jobs['queue']['prune:cache'] ?? $GLOBALS['clPruneOrphan'] ?? null;
    return $job === null ? null : ['since' => $job['asked'], 'count' => $job['count'], 'bytes' => $job['bytes']];
}

/**
 * Clears the build cache in the background: Docker's own `/build/prune` without `all`, at the same socket the numbers come
 * from (`docker builder prune` would take the builder chosen in buildx, perhaps another one). $anew: asked again first,
 * images were just removed.
 */
function clPruneBegin(bool $anew): array
{
    if (clPruneRun() !== null) {
        return ['ok' => false, 'error' => ['key' => 'cleanup_cache_running', 'params' => []]];
    }
    if ($anew) {
        clBuildAsk(true, CL_BUILD_WAIT);
    }
    if (houseDockerSilent()) {
        return ['ok' => false, 'error' => ['key' => 'docker_silent', 'params' => []]];
    }
    $b = clBuildKnown(clCache());
    $job = ['asked' => time(), 'count' => $b['offered'] ?? 0, 'bytes' => $b['reclaimable'] ?? 0];
    clJobAdd('prune:cache', 'prune', [houseDockerApiCommand('POST', '/build/prune', CL_PRUNE_MAX)], CL_PRUNE_MAX + 60, true, $job);
    logLine("Dustdevil clears Docker's build cache: {$job['count']} entries, " . clHuman($job['bytes']) . ' by Docker\'s count');
    return ['ok' => true, 'started' => true];
}

/** Its process noted in RAM, for an agent that starts meanwhile */
function clPruneNote(array $job, int $pid): void
{
    try {
        writeAtomic(RUN_DIR . '/' . CL_PRUNE_RECORD, jsonEncode(['v' => 1, 'pid' => $pid, 'start' => clProcStart($pid), 'asked' => $job['asked'],
            'count' => $job['count'], 'bytes' => $job['bytes']]), 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Dustdevil: ' . $e->getMessage());
    }
}

/**
 * How it ended, for her page: `done` with what Docker says it deleted, `failed` with its words, `slow` (stopped after
 * CL_PRUNE_MAX), `lost`: the agent restarted meanwhile, so nobody heard Docker's answer. Docker is asked anew what is left.
 */
function clPruneEnd(array $last, bool $ask = true): void
{
    @unlink(RUN_DIR . '/' . CL_PRUNE_RECORD);
    unset($GLOBALS['clPruneOrphan']);
    $cache = clCache();
    $cache['prune_last'] = ['at' => time()] + $last;
    if ($last['how'] === 'done') {
        unset($cache['build'], $cache['images_gone']);         // what Docker said before no longer holds
    }
    clSaveCache($cache);
    logLine("Dustdevil: clearing Docker's build cache ended ({$last['how']})" . (isset($last['count']) ? ": {$last['count']} entries, " . clHuman($last['bytes']) . ' by Docker\'s count' : '')
        . (isset($last['detail']) ? ": {$last['detail']}" : ''));
    if ($ask) {
        clBuildAsk(true);
    }
}

/** Docker's answer to `/build/prune` → {how, count?, bytes?, detail?} */
function clPruneResult(string $text, bool $killed): array
{
    if ($killed) {
        return ['how' => 'slow'];
    }
    [$code, $body] = houseDockerApiAnswer($text);
    $j = json_decode($body, true);
    if ($code === 200 && is_array($j)) {
        return ['how' => 'done', 'count' => count((array) ($j['CachesDeleted'] ?? [])), 'bytes' => max(0, (int) ($j['SpaceReclaimed'] ?? 0))];
    }
    return $code === 200 ? ['how' => 'lost'] : ['how' => 'failed', 'detail' => is_string($j['message'] ?? null) ? substr(trim($j['message']), 0, 300) : ($code ? "HTTP $code" : null)];
}

/** Every tick: a clearing an earlier agent started — its process gone, it is over (one look into /proc while there is one) */
function clPruneTick(): void
{
    $o = $GLOBALS['clPruneOrphan'] ?? null;
    if ($o === null || clProcStart($o['pid']) === $o['start']) {       // its curl gives up by itself after CL_PRUNE_MAX
        return;
    }
    clPruneEnd(['how' => 'lost']);
    if (isset($GLOBALS['clRaw'])) {
        clWrite(clBuild());
    }
}

/**
 * At her start: what ran when the agent went. A clearing still going on is shown as running and seen to its end
 * (clPruneTick()); one that is gone is said to be over; questions of «Storage» are said to be cut. Nothing is asked again here.
 */
function clDockerJobsStart(): void
{
    $r = readJson(RUN_DIR . '/' . CL_PRUNE_RECORD);
    if (is_array($r) && is_int($r['pid'] ?? null) && is_int($r['asked'] ?? null)) {
        $start = is_int($r['start'] ?? null) ? $r['start'] : null;
        if ($start !== null && clProcStart($r['pid']) === $start) {
            $GLOBALS['clPruneOrphan'] = ['pid' => $r['pid'], 'start' => $start, 'asked' => $r['asked'], 'count' => (int) ($r['count'] ?? 0), 'bytes' => (int) ($r['bytes'] ?? 0)];
        } else {
            clPruneEnd(['how' => 'lost'], false);
        }
    }
    $before = $cache = clCache();
    $old = $GLOBALS['space']['docker']['df'] ?? null;
    if (!isset($cache['df']) && is_array($old) && is_int($old['at'] ?? null)) {        // up to 2.1.0 all four together, with one time
        $cache['df'] = array_map(fn ($p) => $p + ['at' => $old['at']], array_filter(array_intersect_key($old, array_flip(CL_DF_PARTS)), 'is_array'));
    }
    foreach ((array) ($cache['df_asking'] ?? []) as $part) {
        $cache['df_fail'][$part] = ['at' => time(), 'why' => 'cut'];
    }
    unset($cache['df_asking']);
    if ($cache !== $before) {
        clSaveCache($cache);
    }
}

// --------------------------------------------------------------------- «Storage»: Docker's images, volumes, containers

/**
 * What «Storage» shows of Docker's own count: {df: {at, <part>: {size, reclaimable, count, active, at}}, asking: [part],
 * failed: {<part>: {at, why}}} — each part with its own time; a part Docker didn't answer keeps what it said before.
 */
function clDfState(): array
{
    $cache = clCache();
    $df = array_filter((array) ($cache['df'] ?? []), 'is_array');
    $build = clBuildKnown($cache);
    if ($build !== null) {
        $df['cache'] = $build;
    }
    $failed = (array) ($cache['df_fail'] ?? []) + (isset($cache['build_fail']) ? ['cache' => $cache['build_fail']] : []);
    return ['df' => $df ? ['at' => max(array_map(fn ($p) => (int) ($p['at'] ?? 0), $df))] + $df : null,
            'asking' => array_values((array) ($cache['df_asking'] ?? [])), 'failed' => $failed];
}

/** The click on «Ask Docker»: the three expensive questions, one after the other, each a process of its own (CL_DF_JOB) */
function clDfAsk(): array
{
    $space = spaceScan(false, false);
    if (($space['docker'] ?? null) === null || !file_exists($GLOBALS['houseDockerSock'] ?? HOUSE_DOCKER_SOCK) || houseDockerSilent()) {
        throw new Problem('docker_silent');
    }
    if ($space['docker']['asleep']) {
        throw new Problem('cleanup_asleep', ['name' => 'Docker']);
    }
    clBuildAsk(true, CL_BUILD_WAIT);
    $cache = clCache();
    if (empty($cache['df_asking'])) {
        $cache['df_asking'] = CL_DF_PARTS;
        clSaveCache($cache);
        clDfNext();
    }
    return ['ok' => true, 'state' => spaceDockerAnew()];
}

function clDfNext(): void
{
    $part = array_values((array) (clCache()['df_asking'] ?? []))[0] ?? null;
    if ($part !== null) {
        clJobAdd("df:$part", 'df', [$GLOBALS['clDfCommand'] ?? [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', CL_DF_JOB, $part]], CL_DF_WAIT + 60, true);
    }
}

/** php agent.php job cleanup-docker-df <part>: the question in a process of its own; prints dockerDiskAsk()'s answer */
function clDfJob(array $args): int
{
    $part = $args[0] ?? '';
    if (!in_array($part, CL_DF_PARTS, true)) {
        return 2;
    }
    echo jsonEncode(dockerDiskAsk($part, CL_DF_WAIT)), "\n";
    return 0;
}

/** A question of «Storage» ended: its answer, or that there was none (never asked again by itself); then the next one */
function clDfDone(string $part, string $text, bool $killed): void
{
    $r = json_decode($text, true);
    $cache = clCache();
    if (!$killed && ($r['ok'] ?? false) && is_array($r['data'] ?? null)) {
        $cache['df'][$part] = $r['data'] + ['at' => time()];
        unset($cache['df_fail'][$part]);
    } else {
        $why = $killed ? 'slow' : (in_array($r['why'] ?? null, ['slow', 'answer'], true) ? $r['why'] : 'answer');
        $cache['df_fail'][$part] = ['at' => time(), 'why' => $why];
        logLine("Dustdevil asked Docker about its $part: " . ($why === 'slow' ? 'no answer in ' . CL_DF_WAIT . ' s' : 'no answer she can read') . ' - asked again only on a click');
    }
    $cache['df_asking'] = array_values(array_diff((array) ($cache['df_asking'] ?? []), [$part]));
    clSaveCache($cache);
    clDfNext();
    spaceDockerAnew();
}

// --------------------------------------------------------------------- Docker's volumes

/**
 * Where her storeroom for Docker's volumes lies: beside Docker's data — the share folder of DOCKER_IMAGE_FILE (the
 * docker.img or the docker folder) on the pool or disk that holds it, `<that>/.UnraidSecretaryOffice-trash`, so a copy
 * stays on the pool it came from. A user share is looked for on its pool first, then on every awake root (a sleeping
 * one is never looked at — Docker's data lies on a disk that is awake anyway). null when it can't be told.
 *
 * @return array{pool: string, root: string, asleep: bool}|null
 */
function clVolumePlace(?array $cfg = null, ?array $ctx = null, string $mnt = '/mnt'): ?array
{
    $cfg ??= readCfg('/boot/config/docker.cfg');
    $ctx ??= $GLOBALS['clCtx'];
    $file = rtrim((string) ($cfg['DOCKER_IMAGE_FILE'] ?? ''), '/');
    if (!clTrashPathOk($file) || !preg_match('#^/mnt/([^/]+)/([^/]+)(/.*)?\z#', $file, $m)
        || in_array($m[1], ['disks', 'remotes', 'addons', 'rootshare'], true) || storeroomName($m[2])) {
        return null;
    }
    $rest = $m[3] ?? '';
    $found = null;
    if ($m[1] === 'user' || $m[1] === 'user0') {
        $pool = (string) (clShareCfg($m[2])['shareCachePool'] ?? '');
        foreach (array_unique(array_merge(isset($ctx['roots'][$pool]) ? [$pool] : [], array_map('strval', array_keys($ctx['roots'])))) as $name) {
            if (!clPoolAsleep($name, $ctx['asleep']) && file_exists("$mnt/$name/{$m[2]}$rest")) {
                $found = $name;
                break;
            }
        }
    } elseif (isset($ctx['roots'][$m[1]])) {
        $found = $m[1];
    }
    return $found === null ? null : ['pool' => $found, 'root' => "$mnt/$found/{$m[2]}/" . CL_TRASH, 'asleep' => clPoolAsleep($found, $ctx['asleep'])];
}

/**
 * A volume as Docker tells it (docker volume inspect): name, driver, labels, options, mountpoint — null when Docker
 * has none of that name (or doesn't answer)
 *
 * @return array{name: string, driver: string, labels: array<string, string>, options: array<string, string>, mountpoint: string}|null
 */
function clVolumeInspect(string $docker, string $name): ?array
{
    if (!preg_match(CL_VOLUME_NAME, $name)) {
        return null;
    }
    [$exit, $json] = houseDocker(['volume', 'inspect', $name], HOUSE_DOCKER_WAIT, $docker);      // a look: the house's short wait
    $v = $exit === 0 ? (json_decode($json, true)[0] ?? null) : null;
    if (!is_array($v) || ($v['Name'] ?? null) !== $name) {
        return null;
    }
    $map = fn ($x) => array_map('strval', array_filter(is_array($x) ? $x : [], 'is_scalar'));
    return ['name' => $name, 'driver' => (string) ($v['Driver'] ?? ''), 'labels' => $map($v['Labels'] ?? []), 'options' => $map($v['Options'] ?? []),
            'mountpoint' => (string) ($v['Mountpoint'] ?? '')];
}

/**
 * Can she keep a copy? Only a volume of the local driver without options: its data lies in Docker's own folder. With
 * options (type=nfs/cifs, a bind of a folder, tmpfs) or another driver what it holds lies elsewhere — nothing to copy;
 * such a volume is removed for good, as the page says.
 */
function clVolumeKeepable(array $v): bool
{
    return ($v['driver'] ?? '') === 'local' && !($v['options'] ?? []) && clTrashPathOk((string) ($v['mountpoint'] ?? ''));
}

/**
 * A volume's record from a manifest (it lies in a share — others may write there): exactly the shape she writes —
 * the local driver, no options, labels of plain keys and values — or null (then it can't go back)
 *
 * @return array{name: string, driver: string, labels: array<string, string>, options: array{}}|null
 */
function clVolumeRecord(mixed $v, string $name): ?array
{
    if (!is_array($v) || ($v['name'] ?? null) !== $name || !preg_match(CL_VOLUME_NAME, $name) || ($v['driver'] ?? null) !== 'local'
        || ($v['options'] ?? []) !== [] || !is_array($v['labels'] ?? []) || count($v['labels'] ?? []) > CL_VOLUME_LABELS) {
        return null;
    }
    $labels = [];
    foreach ($v['labels'] ?? [] as $k => $x) {
        if (!preg_match(CL_VOLUME_LABEL, (string) $k) || !is_string($x) || strlen($x) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $x)) {
            return null;
        }
        $labels[(string) $k] = $x;
    }
    return ['name' => $name, 'driver' => 'local', 'labels' => $labels, 'options' => []];
}

/**
 * docker volume rm; a volume whose folder is gone already («no such file or directory») is removed with -f — then it
 * counts as removed (nothing was there to keep). Docker refuses a volume a container uses, with -f too.
 */
function clVolumeRm(string $docker, string $name): void
{
    [$exit, , $err] = houseDocker(['volume', 'rm', $name], 120, $docker);
    if ($exit !== 0 && stripos($err, 'no such file or directory') !== false) {
        [$exit, , $err] = houseDocker(['volume', 'rm', '-f', $name], 120, $docker);
    }
    if ($exit !== 0) {
        throw new Problem('cleanup_docker_failed', ['name' => $name, 'detail' => trim(substr($err, -300))]);
    }
}

/**
 * A command that may run long (a volume's copy): like run(), but the agent's pulse goes on meanwhile (every
 * CL_VOLUME_PULSE s), so the page and the watch don't take the busy agent for a gone one
 *
 * @return array{0: int, 1: string, 2: string}
 */
function clRunLong(array $command, int $timeout): array
{
    $env = ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root'];
    $pipes = [];
    $p = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', $env);
    if (!is_resource($p)) {
        return [127, '', 'could not start ' . ($command[0] ?? '?')];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $start = $pulse = hrtime(true) / 1e9;
    $killed = false;
    while (!feof($pipes[1]) || !feof($pipes[2])) {
        $read = array_values(array_filter([$pipes[1], $pipes[2]], fn ($h) => !feof($h)));
        $w = $e = null;
        @stream_select($read, $w, $e, 1, 0);
        foreach ([1, 2] as $fd) {
            if (!feof($pipes[$fd]) && ($chunk = fread($pipes[$fd], 65536)) !== false) {
                if ($fd === 1) {
                    $out = substr($out . $chunk, 0, 65536);
                } else {
                    $err = substr($err . $chunk, -65536);
                }
            }
        }
        if (hrtime(true) / 1e9 - $pulse >= CL_VOLUME_PULSE) {
            $pulse = hrtime(true) / 1e9;
            if (function_exists('agentPulse')) {
                agentPulse();
            }
        }
        if (hrtime(true) / 1e9 - $start > $timeout) {
            proc_terminate($p, 9);
            $killed = true;
            break;
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    return [$killed ? 124 : $code, $out, $killed ? "$err\naborted after $timeout s" : $err];
}

/**
 * One volume out of Docker: a volume she can keep is copied into the storeroom first (clVolumeStore()), one she can't
 * (another driver, mounted from elsewhere) is removed for good, one whose folder is gone only removed (nothing to keep).
 * $run: the storeroom's run of this request, made with the first volume. Never throws.
 *
 * @return array{ok: bool, stored?: bool, error?: array}
 */
function clVolumeAway(string $docker, string $name, ?array &$run, ?array $place): array
{
    try {
        $v = clVolumeInspect($docker, $name) ?? throw new Problem('cleanup_docker_failed', ['name' => $name, 'detail' => 'no such volume']);
        if (!clVolumeKeepable($v)) {
            clVolumeRm($docker, $name);
            logLine("Dustdevil removed Docker's volume $name for good (driver {$v['driver']}" . ($v['options'] ? ', mounted from elsewhere' : '') . ' — nothing to copy)');
            return ['ok' => true, 'stored' => false];
        }
        clearstatcache(true, $v['mountpoint']);
        if (!file_exists($v['mountpoint']) && !is_link($v['mountpoint'])) {
            clVolumeRm($docker, $name);
            logLine("Dustdevil removed Docker's volume $name — its folder was gone, nothing to keep");
            return ['ok' => true, 'stored' => false];
        }
        if ($place === null) {
            throw new Problem('cleanup_volume_no_place', ['name' => $name]);
        }
        if ($place['asleep']) {
            throw new Problem('cleanup_asleep', ['name' => $name]);
        }
        $item = clVolumeStore($docker, $v, $run, $place['root']);
        logLine("Dustdevil put Docker's volume $name into the storeroom (" . clHuman((int) $item['bytes']) . ", {$run['path']})");
        return ['ok' => true, 'stored' => true];
    } catch (Problem $p) {
        logLine("Dustdevil could not put away Docker's volume $name: " . $p->getMessage());
        return ['ok' => false, 'error' => $p->toArray()];
    }
}

/**
 * Copies a volume into the storeroom and removes it from Docker — only after the copy is complete: what it holds with
 * owners, permissions, times, xattrs and ACLs (cp -a) into `volumes/.<name>.partial`, renamed to `volumes/<name>` once
 * cp finished well, its record (name, driver, labels, options) in the manifest; then docker volume rm. A copy that
 * failed goes again and nothing is removed; Docker refusing the rm (a container took it meanwhile) takes the copy back
 * out. Before copying: the space — what the volume's files hold against what is free where the storeroom lies.
 *
 * @return array the manifest entry
 */
function clVolumeStore(string $docker, array $v, ?array &$run, string $root): array
{
    $name = $v['name'];
    $mp = $v['mountpoint'];
    if (is_link($mp) || !is_dir($mp)) {
        throw new Problem('cleanup_volume_copy_failed', ['name' => $name, 'detail' => "$mp is no folder"]);
    }
    // what it holds by its files' sizes: ZFS counts blocks of just-written files only once they are committed (a fresh
    // 3 MB file: «6 KB»), so blocks on disk could let a copy start that doesn't fit
    [$exit, $out, $err] = clRunLong(['du', '-s', '-B1', '-x', '--apparent-size', $mp], 3600);
    $need = $exit === 0 && preg_match('/^(\d+)\s/', $out, $m) ? (int) $m[1] : null;
    if ($need === null) {
        throw new Problem('cleanup_volume_copy_failed', ['name' => $name, 'detail' => trim(substr($err, -300)) ?: 'du failed']);
    }
    $free = ($GLOBALS['clVolumeFree'] ?? fn (string $p) => @disk_free_space($p))(is_dir($root) ? $root : dirname($root));     // tests: a full pool
    if ($free !== false && $need > $free * 0.95) {
        throw new Problem('cleanup_volume_no_space', ['name' => $name, 'need' => clHuman($need), 'free' => clHuman((int) $free), 'path' => dirname($root)]);
    }
    $run ??= clRunCreate($root);
    $dir = $run['path'] . '/volumes';
    if (!is_dir($dir)) {
        if (is_link($dir) || !@mkdir($dir, 0775)) {
            throw new Problem('cleanup_trash_failed', ['path' => $dir]);
        }
        @lchown($dir, FILE_UID);
        @lchgrp($dir, FILE_GID);
    }
    $final = "$dir/$name";
    $partial = "$dir/.$name.partial";
    if (file_exists($final) || is_link($final) || file_exists($partial) || is_link($partial)) {
        throw new Problem('cleanup_target_exists', ['path' => $final]);
    }
    [$exit, , $err] = clRunLong([$GLOBALS['clVolumeCp'] ?? 'cp', '-a', '--', $mp, $partial], CL_VOLUME_COPY_MAX);      // tests: a cp that fails
    if ($exit !== 0 || !@rename($partial, $final)) {
        clRunLong(['rm', '-rf', '--', $partial], 3600);
        throw new Problem('cleanup_volume_copy_failed', ['name' => $name, 'detail' => trim(substr($err, -300)) ?: 'rename failed']);
    }
    $item = ['kind' => 'volume', 'name' => $name, 'label' => $v['driver'], 'from' => $mp, 'as' => "volumes/$name", 'bytes' => $need,
             'volume' => ['name' => $name, 'driver' => $v['driver'], 'labels' => $v['labels'], 'options' => $v['options']]];
    $run['items'][] = $item;
    clManifestWrite($run);
    try {
        clVolumeRm($docker, $name);
    } catch (Problem $p) {
        array_pop($run['items']);                   // still Docker's: the copy goes again
        clManifestWrite($run);
        clRunLong(['rm', '-rf', '--', $final], 3600);
        throw $p;
    }
    return $item;
}

/**
 * «Put back» of a volume: docker volume create with its recorded name and labels (the local driver, as she only keeps
 * those), then the copy copied into the new volume's folder (cp -a -T: its own owner and permissions too) — never when
 * Docker has a volume of that name (said so). A copy that fails removes the volume just made; the storeroom keeps its
 * copy. Done, the storeroom's copy goes in the background (clVolumeDrop()).
 */
function clVolumeBack(string $docker, array $run, array $it): void
{
    $v = $it['volume'] ?? null;
    $src = $run['path'] . '/' . $it['as'];
    if (!is_array($v) || basename($it['as']) !== $v['name'] || !clRunPathOk($run['path'], $it['as']) || is_link($src) || !is_dir($src)) {
        throw new Problem('cleanup_no_way_back', ['name' => $it['name']]);
    }
    $name = $v['name'];
    if (clVolumeInspect($docker, $name) !== null) {
        throw new Problem('cleanup_volume_exists', ['name' => $name]);
    }
    $create = ['volume', 'create', '--driver', 'local'];
    foreach ($v['labels'] as $k => $x) {
        array_push($create, '--label', "$k=$x");
    }
    $create[] = $name;
    [$exit, , $err] = houseDocker($create, 60, $docker);
    if ($exit !== 0) {
        throw new Problem('cleanup_volume_back_failed', ['name' => $name, 'detail' => trim(substr($err, -300))]);
    }
    $new = clVolumeInspect($docker, $name);
    $mp = (string) ($new['mountpoint'] ?? '');
    [$exit, , $err] = $mp !== '' && clTrashPathOk($mp) && !is_link($mp) && is_dir($mp)
        ? clRunLong([$GLOBALS['clVolumeCp'] ?? 'cp', '-a', '-T', '--', $src, $mp], CL_VOLUME_COPY_MAX)
        : [1, '', "no folder for the new volume ($mp)"];
    if ($exit !== 0) {
        try {
            clVolumeRm($docker, $name);
        } catch (Problem) {
            // said below; the storeroom keeps its copy either way
        }
        throw new Problem('cleanup_volume_back_failed', ['name' => $name, 'detail' => trim(substr($err, -300))]);
    }
    clVolumeDrop($run['root'], $src);
}

/**
 * The storeroom's copy of a volume that is back in Docker: renamed into a run of its own being emptied
 * (`<stamp>.purging/volume`, the same filesystem) and removed in the background like any emptied run; where that
 * rename fails, removed right away
 */
function clVolumeDrop(string $root, string $path): void
{
    $stamp = date('Ymd-His');
    for ($i = 2; file_exists("$root/$stamp") || file_exists("$root/$stamp.purging"); $i++) {
        $stamp = date('Ymd-His') . "-$i";
    }
    $dir = "$root/$stamp.purging";
    if (!is_link($root) && @mkdir($dir, 0700) && @rename($path, "$dir/volume")) {
        clPurgeJob($dir, null);
        return;
    }
    @rmdir($dir);
    clRunLong(['rm', '-rf', '--', $path], 3600);
}

/** Measures folders, volumes or trash runs again, when asked */
function clMeasure(array $ids): array
{
    $state = $GLOBALS['clState'] ?? clScan();
    $paths = [];
    foreach (array_merge($state['appdata']['list'], $state['vms']['list'], $state['leftovers']['list'] ?? []) as $f) {
        if (in_array($f['id'], $ids, true)) {
            foreach ($f['parts'] ?? [] as $p) {
                if (empty($p['file'])) {
                    $paths[] = $p['path'];
                }
            }
        }
    }
    foreach ($state['docker']['list'] as $e) {
        if (in_array($e['id'], $ids, true) && $e['kind'] === 'volume' && $e['path']) {
            $paths[] = $e['path'];
        }
    }
    foreach ($state['trash']['runs'] as $r) {
        if (in_array($r['id'], $ids, true) && !$r['purging']) {
            $paths[] = $r['path'];
        }
    }
    if (!$paths) {
        throw new Problem('unknown_target', ['target' => implode(', ', array_slice($ids, 0, 3))]);
    }
    foreach ($paths as $p) {
        clMeasureQueue($p, 0);
    }
    $state = clBuild();
    clWrite($state);
    return ['ok' => true, 'state' => $state];
}

/** A template's XML or a stack's compose files, to read (never the .env: it holds secrets) */
function clDetail(string $id): array
{
    $all = clIndex($GLOBALS['clState'] ?? clScan());
    $e = $all[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
    $files = match ($e['kind']) {
        'template', 'stray' => [$e['path']],
        'userscript' => $e['exists'] ? [$e['path']] : [],
        'sharecfg' => [$e['path']],
        'stack'    => array_values(array_filter([$e['file'], $e['override']])),
        default    => [],
    };
    $out = [];
    foreach ($files as $f) {
        $text = (string) @file_get_contents($f, false, null, 0, CL_TEXT_MAX + 1);
        $out[] = ['path' => $f, 'text' => substr($text, 0, CL_TEXT_MAX), 'cut' => strlen($text) > CL_TEXT_MAX];
    }
    return ['ok' => true, 'files' => $out, 'env' => $e['kind'] === 'stack' ? $e['env'] : null];
}

// --------------------------------------------------------------------- pictures

/**
 * The pictures the user chose: id => [url, png] — an address (url), or a
 * picture uploaded in the page (png: the PNG it made, sent as base64)
 */
function clIconItems(array $r): array
{
    $items = $r['items'] ?? null;
    if (!is_array($items) || !$items || count($items) > 500) {
        throw new Problem('no_selection');
    }
    $out = [];
    foreach ($items as $it) {
        $id = is_array($it) ? ($it['id'] ?? null) : null;
        $url = is_array($it) ? ($it['url'] ?? null) : null;
        $upload = is_array($it) ? ($it['upload'] ?? null) : null;
        if (!is_string($id) || $id === '' || strlen($id) > 300) {
            throw new Problem('invalid_selection');
        }
        if (is_string($upload)) {
            $png = strlen($upload) <= intdiv(CL_UPLOAD_MAX * 4, 3) + 4 ? base64_decode($upload, true) : false;
            if (!is_string($png) || !clIconUploadOk($png)) {
                throw new Problem('cleanup_icon_upload_bad', ['name' => preg_replace('/^icon:/', '', $id)]);
            }
            $out[$id] = ['url' => null, 'png' => $png];
            continue;
        }
        if (!is_string($url) || strlen($url) > 1000) {
            throw new Problem('invalid_selection');
        }
        $out[$id] = ['url' => trim($url), 'png' => null];
    }
    return $out;
}

/** An uploaded picture: a PNG (as the page makes it) of at most CL_UPLOAD_MAX bytes and CL_UPLOAD_SIDE pixels each way */
function clIconUploadOk(string $png): bool
{
    if (strlen($png) > CL_UPLOAD_MAX || strlen($png) < 33 || !str_starts_with($png, "\x89PNG\r\n\x1a\n") || substr($png, 12, 4) !== 'IHDR') {
        return false;
    }
    $size = @getimagesizefromstring($png);
    return is_array($size) && ($size[2] ?? null) === IMAGETYPE_PNG
        && $size[0] >= 1 && $size[1] >= 1 && $size[0] <= CL_UPLOAD_SIDE && $size[1] <= CL_UPLOAD_SIDE
        && str_contains(substr($png, -12), 'IEND');
}

/**
 * Keeps an uploaded picture in the office's icons folder on the flash as
 * <container>.png (new file, then rename; root only — Unraid's downloader runs
 * as root). The same picture already there is used again; another one there
 * stays and the new one gets <container>-2.png …
 * @return array{path: string, created: bool, md5: string}
 */
function clIconStore(string $name, string $png, string $dir = CL_ICON_DIR): array
{
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new Problem('cleanup_icon_write_failed', ['path' => $dir]);
    }
    $base = clIconFileName($name);
    $sum = md5($png);
    for ($i = 1; $i < 100; $i++) {
        $path = "$dir/$base" . ($i > 1 ? "-$i" : '') . '.png';
        if (is_file($path) && md5_file($path) === $sum) {
            return ['path' => $path, 'created' => false, 'md5' => $sum];
        }
        if (!file_exists($path)) {
            $tmp = "$dir/.$base." . getmypid() . '.tmp';
            $ok = @file_put_contents($tmp, $png) === strlen($png);
            @chmod($tmp, 0600);                    // the flash (FAT) may not take it — no matter
            if (!$ok || !@rename($tmp, $path)) {
                @unlink($tmp);
                throw new Problem('cleanup_icon_write_failed', ['path' => $path]);
            }
            return ['path' => $path, 'created' => true, 'md5' => $sum];
        }
    }
    throw new Problem('cleanup_icon_write_failed', ['path' => "$dir/$base.png"]);
}

/**
 * A picture that isn't square (more than 2 % off), as a square PNG of at most
 * CL_SQUARE_SIDE pixels with transparent edges — Unraid draws every picture
 * into a square and would squeeze it. Null when it is square already, isn't a
 * picture, or PHP has no GD.
 */
function clIconSquare(string $file): ?string
{
    if (!function_exists('imagecreatefromstring') || !is_file($file) || filesize($file) > CL_ICON_MAX) {
        return null;
    }
    $img = @imagecreatefromstring((string) file_get_contents($file));
    if (!$img) {
        return null;
    }
    [$w, $h] = [imagesx($img), imagesy($img)];
    if ($w < 1 || $h < 1 || abs($w - $h) <= 0.02 * max($w, $h)) {
        return null;
    }
    $scale = min(1, CL_SQUARE_SIDE / max($w, $h));
    [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
    $side = max($nw, $nh);
    $sq = imagecreatetruecolor($side, $side);
    imagesavealpha($sq, true);
    imagealphablending($sq, false);
    imagefill($sq, 0, 0, imagecolorallocatealpha($sq, 0, 0, 0, 127));
    imagealphablending($sq, true);
    imagecopyresampled($sq, $img, intdiv($side - $nw, 2), intdiv($side - $nh, 2), 0, 0, $nw, $nh, $w, $h);
    ob_start();
    imagepng($sq);
    return (string) ob_get_clean();
}

/** An uploaded picture I stored, gone again — only from the office's icons folder and only while unchanged */
function clIconUnstore(string $path, string $md5, string $dir = CL_ICON_DIR): void
{
    if (dirname($path) === $dir && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*\.png$/', basename($path))
        && is_file($path) && !is_link($path) && md5_file($path) === $md5) {
        @unlink($path);
    }
}

/** A picture address the user typed: http(s), nothing that could break the XML or YAML it goes into */
function clIconUrlOk(string $url): bool
{
    return strlen($url) <= 500 && preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?(/[^\s"\'<>\\\\`{}|^]*)?$#D', $url) === 1;
}

/**
 * Hangs the chosen pictures: each picture is fetched and checked first (a real
 * PNG, at most 1 MB) — nothing is written for a container whose picture isn't.
 * Then per file: the container's user template gets its <Icon>, or the stack's
 * override file the icon label for those services (and Compose Manager's
 * icon_url, if it has none). The old file goes into the storeroom (kind
 * "icon"), so "put back" undoes it. Finally Unraid's cache gets the picture,
 * so it shows right away. Nothing is restarted or re-created. A picture the
 * user uploaded is kept in the office's icons folder on the flash first and
 * set as file:// (put back removes it again, while unchanged).
 */
function clIconsApply(array $items): array
{
    $state = clScan(false, false);
    clGuard($state);
    $all = array_column($state['icons']['list'] ?? [], null, 'id');
    $todo = [];
    $stackTodo = [];                               // stacks' own pictures (icon_url), hung after the containers'
    foreach ($items as $id => ['url' => $url, 'png' => $png]) {
        $e = $all[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
        $p = ['name' => $e['name']];
        if ($e['category'] === 'ok') {
            throw new Problem('cleanup_icon_has', $p);
        }
        if ($e['why'] !== null || $e['category'] === 'none') {
            throw match ($e['why']) {
                'asleep'            => new Problem('cleanup_asleep', $p),
                'manual'            => new Problem('cleanup_icon_manual', $p),
                'indirect_override' => new Problem('cleanup_icon_indirect', $p),
                'no_service'        => new Problem('cleanup_icon_no_service', $p),
                default             => new Problem('cleanup_icon_no_way', $p),
            };
        }
        // one of the pictures found (a local one only as found), an address the user typed, or a picture uploaded (checked already)
        if ($png === null && !in_array($url, array_column($e['candidates'], 'url'), true) && !clIconUrlOk($url)) {
            throw new Problem('cleanup_icon_bad_url', ['url' => $url]);
        }
        if (($e['target'] ?? 'container') === 'stack') {
            // a file is copied into the stack's folder: only where Compose Manager shows it from
            if (($png !== null || str_starts_with((string) $url, 'file://')) && !$e['copy_ok']) {
                throw new Problem('cleanup_icon_stack_far', ['name' => $e['name'], 'path' => $e['dir']]);
            }
            $stackTodo[$id] = $e + ['pick' => $url, 'upload' => $png];
            continue;
        }
        $todo[$id] = $e + ['pick' => $url, 'upload' => $png];
    }

    $web = array_values(array_unique(array_filter(array_column([...$todo, ...$stackTodo], 'pick'), fn ($u) => is_string($u) && !str_starts_with($u, 'file://'))));
    officeTmpEnsure();
    $dir = officeTmpDir() . '/cleanup-icons-' . getmypid();     // the private folder under /tmp, never /run (lib/rundir.php)
    $got = [];
    if ($web) {
        [, $out] = hostNet(clIconFetchCommand($web, $dir), 60);
        $got = clIconFetchResults($out, $web, $dir);
    }
    $results = [];
    $groups = [];
    $stored = [];                                  // uploaded pictures I put into the office's icons folder: path => md5
    foreach ($todo as $id => $e) {
        if ($e['upload'] !== null) {                // kept on the flash first; the template or override file points there
            try {
                $s = clIconStore($e['name'], $e['upload']);
            } catch (Problem $p) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => $p->toArray()];
                continue;
            }
            if ($s['created']) {
                $stored[$s['path']] = $s['md5'];
            }
            $e['pick'] = 'file://' . $s['path'];
            $e['stored'] = $s['created'] ? [$s['path'] => $s['md5']] : [];
        }
        // a picture from the web that isn't square would be squeezed by Unraid: a square copy
        // (transparent edges) in the office's icons folder instead, kept like an upload
        if ($e['upload'] === null && !str_starts_with($e['pick'], 'file://') && ($got[$e['pick']]['ok'] ?? false)) {
            $square = clIconSquare($got[$e['pick']]['file']);
            if ($square !== null) {
                try {
                    $s = clIconStore($e['name'], $square);
                } catch (Problem $p) {
                    $results[] = ['id' => $id, 'ok' => false, 'error' => $p->toArray()];
                    continue;
                }
                if ($s['created']) {
                    $stored[$s['path']] = $s['md5'];
                }
                $e['pick'] = 'file://' . $s['path'];
                $e['stored'] = $s['created'] ? [$s['path'] => $s['md5']] : [];
            }
        }
        if (str_starts_with($e['pick'], 'file://')) {
            $file = substr($e['pick'], 7);
            $got[$e['pick']] = clIconLocal($e['pick']) !== null ? ['ok' => true, 'file' => $file] : ['ok' => false];
        }
        if (!($got[$e['pick']]['ok'] ?? false)) {
            $results[] = ['id' => $id, 'ok' => false, 'error' => ['key' => 'cleanup_icon_fetch_failed', 'params' => ['name' => $e['name'], 'url' => $e['pick']]]];
            continue;
        }
        $groups[$e['path']][] = $e + ['png' => $got[$e['pick']]['file']];
    }

    $root = $state['stacks']['root'];
    $runs = [];
    try {
        foreach ($groups as $path => $list) {
            $first = $list[0];
            try {
                $old = is_file($path) ? @file_get_contents($path, false, null, 0, 1 << 20) : null;
                if ($old === false || ($old === null && $first['category'] === 'template')) {
                    throw new Problem('cleanup_icon_write_failed', ['path' => $path]);
                }
                if ($first['category'] === 'template') {
                    $new = clXmlSetIcon($old, $first['pick'], $path);
                    $trash = CL_FLASH . '/' . CL_TRASH;
                } else {
                    $new = clOverrideSetIcons($old ?? clOverrideTemplate(), array_column($list, 'pick', 'service'), $path);
                    $trash = under($root, '/boot') ? CL_FLASH . '/' . CL_TRASH : dirname($root) . '/' . CL_TRASH;
                }
                $runs[$trash] ??= clRunCreate($trash);
                $as = 'icons/' . substr(md5(dirname($path)), 0, 8) . '/' . basename($path);
                clIconReplace($path, $new, $runs[$trash]['path'] . "/$as", $old === null ? clOverrideTemplate() : null);
                $item = ['kind' => 'icon', 'name' => basename($path), 'label' => implode(', ', array_column($list, 'name')), 'from' => $path,
                         'as' => $as, 'written' => md5($new), 'was' => $old === null ? 'missing' : 'there',
                         'icons' => array_column($list, 'pick', 'name'), 'cache' => [], 'uploads' => []];
                foreach ($list as $e) {
                    $item['cache'] += clIconSeed($e['name'], $e['png']);
                    $item['uploads'] += $e['stored'] ?? [];
                }
                if ($first['category'] === 'compose' && !in_array($first['project'], array_column($stackTodo, 'folder'), true)) {
                    $item['icon_url'] = clIconUrlFile(dirname($path), $list, $all);     // unless the stack's own row is hung too
                }
                $runs[$trash]['items'][] = $item;
                clManifestWrite($runs[$trash]);
                $stored = array_diff_key($stored, $item['uploads']);     // theirs now: put back takes them away again
                foreach ($list as $e) {
                    $results[] = ['id' => $e['id'], 'ok' => true, 'how' => $e['category']];
                }
                logLine("Dustdevil hung pictures for {$item['label']} ($path; the old file is in the storeroom)");
            } catch (Problem $p) {
                foreach ($list as $e) {
                    $results[] = ['id' => $e['id'], 'ok' => false, 'error' => $p->toArray()];
                }
                logLine("Dustdevil could not hang pictures in $path: " . $p->getMessage());
            }
        }
        foreach ($stackTodo as $id => $e) {
            try {
                clIconStackHang($e, $got, $root, $runs);
                $results[] = ['id' => $id, 'ok' => true, 'how' => 'stack'];
            } catch (Problem $p) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => $p->toArray()];
                logLine("Dustdevil could not hang the picture of stack {$e['name']}: " . $p->getMessage());
            }
        }
    } finally {
        clIconTidy($dir);
        foreach ($stored as $file => $sum) {           // uploaded for a file I couldn't change: not kept
            clIconUnstore($file, $sum);
        }
        foreach ($runs as $x) {
            if (!$x['items']) {
                clRunTidy($x['path'], $x['root']);
            }
        }
    }
    return ['ok' => true, 'results' => $results, 'state' => clScan()];
}

/**
 * A stack's own picture: its icon_url in Compose Manager's folder, the way its
 * settings write it — an address as it is; a picture on this server, an uploaded
 * one or one from the web that isn't square as a PNG copied into the stack's
 * folder (icon.png, icon-2.png …; the same one there is used again). The old
 * icon_url goes into the storeroom (kind "icon"; none: put back removes it, and
 * the copy while unchanged). Shown on the Docker page's next load; nothing restarts.
 * $got: the addresses fetched and checked (clIconFetchResults()); $runs: the storeroom's runs of this apply.
 */
function clIconStackHang(array $e, array $got, string $root, array &$runs): void
{
    $dir = $e['dir'];
    $file = "$dir/icon_url";
    $bytes = $e['upload'];
    $value = null;
    if ($bytes === null && str_starts_with($e['pick'], 'file://')) {
        $src = clIconLocal($e['pick']) !== null ? substr($e['pick'], 7) : null;
        $bytes = $src !== null ? (clIconSquare($src) ?? @file_get_contents($src, false, null, 0, CL_ICON_MAX + 1)) : false;
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > CL_ICON_MAX) {
            throw new Problem('cleanup_icon_fetch_failed', ['name' => $e['name'], 'url' => $e['pick']]);
        }
    } elseif ($bytes === null) {
        $f = $got[$e['pick']] ?? null;
        if (!($f['ok'] ?? false) || !clStackIconOk($e['pick'])) {
            throw new Problem('cleanup_icon_fetch_failed', ['name' => $e['name'], 'url' => $e['pick']]);
        }
        $bytes = $e['copy_ok'] ? clIconSquare($f['file']) : null;      // Unraid would squeeze it
        $value = $bytes === null ? $e['pick'] : null;
    }
    $copies = [];
    try {
        if ($value === null) {
            $s = clStackIconStore($dir, $bytes);
            $value = $s['path'];
            $copies = $s['created'] ? [$s['path'] => $s['md5']] : [];
        }
        // as it is now: someone may have set one meanwhile
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new Problem('cleanup_icon_write_failed', ['path' => $file]);
        }
        $old = is_file($file) ? @file_get_contents($file, false, null, 0, 1 << 20) : null;
        if ($old === false) {
            throw new Problem('cleanup_icon_write_failed', ['path' => $file]);
        }
        if ($old !== null && clStackIconOk(trim($old))) {
            throw new Problem('cleanup_icon_has', ['name' => $e['name']]);
        }
        $trash = under($root, '/boot') ? CL_FLASH . '/' . CL_TRASH : dirname($root) . '/' . CL_TRASH;
        $runs[$trash] ??= clRunCreate($trash);
        $as = 'icons/' . substr(md5($dir), 0, 8) . '/icon_url';
        clIconReplace($file, $value, $runs[$trash]['path'] . "/$as", $old === null ? '' : null);
    } catch (Problem $p) {
        foreach ($copies as $path => $sum) {
            clIconUnstore($path, $sum, $dir);
        }
        throw $p;
    }
    $runs[$trash]['items'][] = ['kind' => 'icon', 'name' => 'icon_url', 'label' => $e['name'], 'from' => $file, 'as' => $as,
                                'written' => md5($value), 'was' => $old === null ? 'missing' : 'there', 'icons' => [$e['name'] => $value],
                                'cache' => [], 'uploads' => [], 'copies' => $copies];
    clManifestWrite($runs[$trash]);
    logLine("Dustdevil hung the picture of stack {$e['name']} ($file; the old state is in the storeroom)");
}

/**
 * A picture for a stack's icon_url, kept in the stack's folder as icon.png (a new
 * file of our own, then rename — the folder may lie in a share). The same picture
 * there is used again; another file of that name stays and this one gets icon-2.png …
 * @return array{path: string, created: bool, md5: string}
 */
function clStackIconStore(string $dir, string $png): array
{
    $sum = md5($png);
    for ($i = 1; $i < 100; $i++) {
        $path = "$dir/icon" . ($i > 1 ? "-$i" : '') . '.png';
        if (is_file($path) && !is_link($path) && md5_file($path) === $sum) {
            return ['path' => $path, 'created' => false, 'md5' => $sum];
        }
        if (!file_exists($path) && !is_link($path)) {
            $tmp = writeNewFile("$dir/.icon", $png, 0644);
            if ($tmp === null || file_exists($path) || !@rename($tmp, $path)) {
                if ($tmp !== null) {
                    @unlink($tmp);
                }
                throw new Problem('cleanup_icon_write_failed', ['path' => $path]);
            }
            return ['path' => $path, 'created' => true, 'md5' => $sum];
        }
    }
    throw new Problem('cleanup_icon_write_failed', ['path' => "$dir/icon.png"]);
}

/**
 * The template with its <Icon> set — only that element changes (inserted after
 * <Repository> if it has none). Refuses a file that doesn't look like Unraid's.
 */
function clXmlSetIcon(string $xml, string $url, string $where): string
{
    $shape = new Problem('cleanup_icon_shape', ['path' => $where]);
    if (!preg_match('#<Container\b#', $xml) || !preg_match('#</Container>\s*$#', $xml)) {
        throw $shape;
    }
    $element = '<Icon>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</Icon>';
    $plain = '#<Icon\s*/>|<Icon>[^<]*</Icon>#';
    $n = preg_match_all($plain, $xml);
    if ($n > 1 || preg_match_all('#<Icon\b#', $xml) !== $n) {
        throw $shape;                              // two of them, attributes, CDATA …
    }
    if ($n === 1) {
        return preg_replace_callback($plain, fn () => $element, $xml, 1);
    }
    if (!preg_match('#^([ \t]*)<Repository>[^<]*</Repository>[ \t]*(\r?\n)#m', $xml, $m, PREG_OFFSET_CAPTURE)) {
        throw $shape;
    }
    $at = $m[0][1] + strlen($m[0][0]);
    return substr($xml, 0, $at) . $m[1][0] . $element . $m[2][0] . substr($xml, $at);
}

/** A YAML mapping key, without its quotes */
function clYamlKey(string $key): string
{
    $q = $key[0] ?? '';
    if (strlen($key) >= 2 && ($q === '"' || $q === "'") && $key[-1] === $q) {
        return $q === "'" ? str_replace("''", "'", substr($key, 1, -1)) : stripcslashes(substr($key, 1, -1));
    }
    return $key;
}

/**
 * Sets net.unraid.docker.icon for some services in a Compose Manager override
 * file, in the shape Compose Manager writes it (js-yaml: two spaces, single
 * quotes): an existing icon line gets the new value, a service without one gets
 * the line in its labels, a service the file doesn't have yet gets the block
 * Compose Manager would give it. Everything else stays as it is. No YAML
 * library: what isn't that plain shape (tabs, other indentation, flow style
 * other than "services: {}" or "labels: {}", anchors, tags, labels as a list)
 * is refused rather than guessed.
 *
 * @param array<string, string> $icons service => picture URL
 */
function clOverrideSetIcons(string $text, array $icons, string $where): string
{
    $shape = fn (): Problem => new Problem('cleanup_icon_shape', ['path' => $where]);
    $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
    $lines = explode("\n", str_replace("\r\n", "\n", $text));
    if (end($lines) === '') {
        array_pop($lines);
    }
    $quote = fn (string $s): string => "'" . str_replace("'", "''", $s) . "'";
    $key = '(\'[^\']*\'|"[^"]*"|[A-Za-z0-9_.\/-]+)';
    $plainValue = fn (string $v): bool => $v === '' || $v[0] === '#' || preg_match('/^(\'([^\']|\'\')*\'|"([^"\\\\]|\\\\.)*"|[^&*!|>{}\[\]\'"#%@`\s][^#]*?)(\s+#.*)?$/', $v) === 1;

    $services = null;          // line of "services:"
    $flow = false;             // "services: {}"
    $blocks = [];              // service => [start, end, labels line, labels flow?, icon line, managed line, last label line]
    $top = null;
    $svc = null;
    $sub = null;
    $last = null;              // last line that belongs to services
    foreach ($lines as $i => $line) {
        if (str_contains($line, "\t")) {
            throw $shape();
        }
        if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
            continue;
        }
        $indent = strlen($line) - strlen(ltrim($line, ' '));
        $body = rtrim(substr($line, $indent));
        if ($indent === 0) {
            if (!preg_match('/^' . $key . '\s*:(.*)$/', $body, $m)) {
                throw $shape();
            }
            $top = clYamlKey($m[1]);
            $svc = $sub = null;
            if ($top === 'services') {
                $rest = trim(preg_replace('/(^|\s)#.*$/', '', $m[2]));
                if ($services !== null || ($rest !== '' && $rest !== '{}')) {
                    throw $shape();
                }
                $services = $last = $i;
                $flow = $rest === '{}';
            }
            continue;
        }
        if ($top !== 'services') {
            continue;                              // networks, volumes, x-… stay as they are
        }
        if ($flow) {
            throw $shape();
        }
        $last = $i;
        if ($indent === 2) {
            if (!preg_match('/^' . $key . '\s*:\s*(#.*)?$/', $body, $m)) {
                throw $shape();
            }
            $svc = clYamlKey($m[1]);
            $sub = null;
            if (isset($blocks[$svc])) {
                throw $shape();
            }
            $blocks[$svc] = ['start' => $i, 'end' => $i, 'labels' => null, 'flow' => false, 'icon' => null, 'managed' => null, 'last' => null];
            continue;
        }
        if ($svc === null || $indent < 4 || $indent % 2) {
            throw $shape();
        }
        $blocks[$svc]['end'] = $i;
        if ($indent === 4) {
            if (!preg_match('/^' . $key . '\s*:(.*)$/', $body, $m) || clYamlKey($m[1]) === '<<') {
                throw $shape();
            }
            $sub = clYamlKey($m[1]);
            if ($sub === 'labels') {
                $rest = trim(preg_replace('/(^|\s)#.*$/', '', $m[2]));
                if ($blocks[$svc]['labels'] !== null || ($rest !== '' && $rest !== '{}')) {
                    throw $shape();
                }
                $blocks[$svc]['labels'] = $blocks[$svc]['last'] = $i;
                $blocks[$svc]['flow'] = $rest === '{}';
            }
            continue;
        }
        if ($sub !== 'labels') {
            continue;                              // environment, volumes … of the service: not mine
        }
        // a label: "      key: value", nothing deeper, no list
        if ($indent !== 6 || $blocks[$svc]['flow'] || !preg_match('/^' . $key . ':(?:\s+(.*))?$/', $body, $m)
            || clYamlKey($m[1]) === '<<' || !$plainValue($m[2] ?? '')) {
            throw $shape();
        }
        $blocks[$svc]['last'] = $i;
        if (clYamlKey($m[1]) === CL_ICON_LABEL) {
            $blocks[$svc]['icon'] = ['line' => $i, 'key' => $m[1]];
        } elseif (clYamlKey($m[1]) === 'net.unraid.docker.managed') {
            $blocks[$svc]['managed'] = $i;
        }
    }

    $replace = [];             // line => new line
    $after = [];               // line => lines to add after it (-1: at the end)
    $added = [];               // services the file doesn't have yet
    foreach ($icons as $service => $url) {
        $service = (string) $service;
        $label = '      ' . CL_ICON_LABEL . ': ' . $quote($url);
        $b = $blocks[$service] ?? null;
        if ($b === null) {
            $name = preg_match('/^(\d+(\.\d+)?|y|n|yes|no|true|false|null|on|off|~)$/i', $service) ? $quote($service) : $service;
            array_push($added, "  $name:", '    labels:', "      net.unraid.docker.managed: 'composeman'", $label);
        } elseif ($b['icon'] !== null) {
            $replace[$b['icon']['line']] = '      ' . $b['icon']['key'] . ': ' . $quote($url);
        } elseif ($b['labels'] !== null && $b['flow']) {
            $replace[$b['labels']] = '    labels:';
            $after[$b['labels']][] = $label;
        } elseif ($b['labels'] !== null) {
            $after[$b['managed'] ?? $b['labels']][] = $label;
        } else {
            $after[$b['end']] = array_merge($after[$b['end']] ?? [], ['    labels:', $label]);
        }
    }
    if ($added) {
        if ($services === null) {
            $after[-1] = array_merge(['services:'], $added);
        } elseif ($flow) {
            $replace[$services] = 'services:';
            $after[$services] = $added;
        } else {
            $after[$last] = array_merge($after[$last] ?? [], $added);
        }
    }
    $out = [];
    foreach ($lines as $i => $line) {
        $out[] = $replace[$i] ?? $line;
        foreach ($after[$i] ?? [] as $l) {
            $out[] = $l;
        }
    }
    foreach ($after[-1] ?? [] as $l) {
        $out[] = $l;
    }
    return implode($eol, $out) . $eol;
}

/**
 * Swaps a small file for its new version: the new one is written next to it
 * first, the old one is renamed into the storeroom ($stash), then the new one
 * takes its place — on the flash one small write and two renames. When there
 * was none, the storeroom gets $placeholder (what Compose Manager starts a
 * stack's override file with), so the lot shows what it is about.
 */
function clIconReplace(string $target, string $content, string $stash, ?string $placeholder = null): void
{
    // a new file of our own: a stack's folder may lie in a share others can write to
    $tmp = writeNewFile(dirname($target) . '/.' . basename($target), $content, is_file($target) ? (fileperms($target) & 0777) : 0644);
    if ($tmp === null) {
        throw new Problem('cleanup_icon_write_failed', ['path' => $target]);
    }
    try {
        if ($placeholder === null) {
            clMove($target, $stash);
        } else {
            if (file_exists($target) || file_exists($stash)) {
                throw new Problem('cleanup_target_exists', ['path' => file_exists($target) ? $target : $stash]);
            }
            if ((!is_dir(dirname($stash)) && !@mkdir(dirname($stash), 0775, true)) || @file_put_contents($stash, $placeholder) === false) {
                throw new Problem('cleanup_trash_failed', ['path' => dirname($stash)]);
            }
        }
    } catch (Problem $p) {
        @unlink($tmp);
        throw $p;
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        if ($placeholder === null) {
            @rename($stash, $target);             // as it was
        } else {
            @unlink($stash);
        }
        throw new Problem('cleanup_icon_write_failed', ['path' => $target]);
    }
}

/**
 * Puts a picture into Unraid's cache, so its Docker page and Dashboard show it
 * now (until the container is updated, when Unraid fetches it anew): both
 * copies of <name>-icon.png, and the path in docker.json — like Compose
 * Manager does it. Unraid's folders are never created. @return array<string, string> file => md5
 */
function clIconSeed(string $name, string $png, array $dirs = [CL_DM_RAM, CL_DM_DISK], string $json = CL_DM_JSON, string $web = CL_DM_WEB): array
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $name) || !clIsPicture($png, true)) {
        return [];
    }
    $done = [];
    $sum = (string) md5_file($png);
    foreach ($dirs as $dir) {
        $tmp = "$dir/.$name-icon.png." . getmypid();
        if (is_dir($dir) && @copy($png, $tmp) && @chmod($tmp, 0644) && @rename($tmp, "$dir/$name-icon.png")) {
            $done["$dir/$name-icon.png"] = $sum;
        } else {
            @unlink($tmp);
        }
    }
    if (isset($done[$dirs[0] . "/$name-icon.png"]) && is_dir(dirname($json))) {
        clIconPoint($json, $name, "$web/$name-icon.png");
    }
    return $done;
}

/** docker.json: the container's picture is this one (Unraid keeps what it remembers as long as the file is there) */
function clIconPoint(string $json, string $name, string $web): void
{
    $h = @fopen($json, 'c+');
    if (!$h) {
        return;
    }
    if (flock($h, LOCK_EX)) {
        $raw = (string) stream_get_contents($h);
        $info = trim($raw) === '' ? [] : json_decode($raw, true);
        if (is_array($info) && ($info[$name]['icon'] ?? null) !== $web) {     // a file Unraid is just writing: left alone
            $info[$name] = (is_array($info[$name] ?? null) ? $info[$name] : []);
            $info[$name]['icon'] = $web;
            rewind($h);
            ftruncate($h, 0);
            fwrite($h, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            fflush($h);
        }
        flock($h, LOCK_UN);
    }
    fclose($h);
}

/**
 * Compose Manager's own picture for the stack (in its list), when it has none:
 * the stack's main app (clIconMainRank()), never its database or cache, and a
 * side part like machine learning only when no better one is in the stack —
 * only when that app is among the pictures hung now, and only an address the
 * browser can load (not a file on the server). $all: the room's containers.
 * @return ?array what to undo: path, md5, was (missing / empty)
 */
function clIconUrlFile(string $dir, array $list, array $all): ?array
{
    $file = "$dir/icon_url";
    $was = is_file($file) ? trim((string) @file_get_contents($file, false, null, 0, 4096)) : null;
    if ($was !== null && $was !== '') {
        return null;
    }
    $e = clIconStackPick($list, $all);
    if ($e === null || @file_put_contents($file, $e['pick']) === false) {
        return null;
    }
    return ['path' => $file, 'md5' => md5($e['pick']), 'was' => $was === null ? 'missing' : 'empty'];
}

/**
 * Of the pictures hung now in a stack, the one of its main app — or null when
 * that app isn't among them (a better one in the stack, $all, keeps its turn)
 */
function clIconStackPick(array $list, array $all): ?array
{
    $best = null;
    foreach ($list as $e) {
        $rank = is_string($e['pick']) && !str_starts_with($e['pick'], 'file://') ? clIconMainRank($e) : null;
        if ($rank !== null && ($best === null || $rank < $best[0])) {
            $best = [$rank, $e];
        }
    }
    if ($best === null) {
        return null;
    }
    $first = $best[1];
    foreach ($all as $o) {
        if (($o['project'] ?? null) === $first['project'] && !in_array($o['id'], array_column($list, 'id'), true)) {
            $rank = clIconMainRank($o);
            if ($rank !== null && $rank < $best[0]) {
                return null;
            }
        }
    }
    return $first;
}

/**
 * How much a stack's container looks like its main app: 0 named like the
 * project, 1 a "server", "app" or "web", 2 holds the project's name, 3 something
 * else, 4 a side part (machine learning, worker); null a database or cache
 */
function clIconMainRank(array $e): ?int
{
    $norm = fn (string $s): string => (string) preg_replace('/[^a-z0-9]+/', '', strtolower($s));
    $names = array_values(array_filter([(string) ($e['service'] ?? ''), (string) ($e['name'] ?? '')]));
    foreach ($names as $n) {
        if (preg_match(CL_ICON_HELPERS, $n)) {
            return null;
        }
    }
    if (in_array(clIconTableSlug(clIconRepo((string) ($e['image'] ?? ''))[1]), CL_ICON_DB_LOGOS, true)) {
        return null;
    }
    $project = $norm((string) ($e['project'] ?? ''));
    $rank = $names ? PHP_INT_MAX : 3;
    foreach ($names as $n) {
        $rank = min($rank, match (true) {
            $project !== '' && $norm($n) === $project            => 0,
            preg_match(CL_ICON_SIDE, $n) === 1                    => 4,
            preg_match(CL_ICON_MAIN, $n) === 1                    => 1,
            $project !== '' && str_contains($norm($n), $project)  => 2,
            default                                               => 3,
        });
    }
    return $rank;
}

/** Where a picture's file may be put back to: a user template, or the override file or icon_url of a stack in Compose Manager's folder */
function clIconHome(string $from, string $composeRoot): string
{
    if (dirname($from) === CL_TEMPLATES && preg_match('/^my-[^\/]+\.xml$/', basename($from))) {
        return CL_TEMPLATES;
    }
    return (in_array(basename($from), CL_OVERRIDE_FILES, true) || basename($from) === 'icon_url') && dirname($from, 2) === $composeRoot ? dirname($from) : '';
}

/**
 * Puts a picture's file back: the old version replaces the one I wrote — only
 * while that is unchanged (Unraid rewrites a template whenever the container
 * is edited; that wouldn't be mine to throw away). What I added beside it goes
 * too, as far as nobody changed it: icon_url, the copies in Unraid's cache,
 * pictures the user uploaded for it, a stack's picture copied into its folder.
 */
function clIconPutBack(string $stash, array $m, array $dirs = [CL_DM_RAM, CL_DM_DISK], string $iconDir = CL_ICON_DIR): void
{
    $from = (string) $m['from'];
    if (!is_file($from) || md5_file($from) !== ($m['written'] ?? null)) {
        throw new Problem('cleanup_icon_changed', ['path' => $from]);
    }
    if (($m['was'] ?? 'there') === 'missing') {
        if (!@unlink($from)) {
            throw new Problem('cleanup_move_failed', ['path' => $from, 'detail' => error_get_last()['message'] ?? '']);
        }
        @unlink($stash);
    } elseif (!@rename($stash, $from)) {
        throw new Problem('cleanup_move_failed', ['path' => $from, 'detail' => error_get_last()['message'] ?? '']);
    }
    $u = $m['icon_url'] ?? null;
    if (is_array($u) && is_string($u['path'] ?? null) && $u['path'] === dirname($from) . '/icon_url'
        && is_file($u['path']) && md5_file($u['path']) === ($u['md5'] ?? null)) {
        ($u['was'] ?? '') === 'empty' ? @file_put_contents($u['path'], '') : @unlink($u['path']);
    }
    foreach ((array) ($m['cache'] ?? []) as $file => $sum) {
        if (in_array(dirname((string) $file), $dirs, true) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*-icon\.png$/', basename((string) $file))
            && is_file((string) $file) && md5_file((string) $file) === $sum) {
            @unlink((string) $file);
        }
    }
    foreach ((array) ($m['uploads'] ?? []) as $file => $sum) {      // pictures uploaded for it: gone again, while unchanged
        clIconUnstore((string) $file, (string) $sum, $iconDir);
    }
    foreach ((array) ($m['copies'] ?? []) as $file => $sum) {       // a stack's picture copied into its folder: the same
        clIconUnstore((string) $file, (string) $sum, dirname($from));
    }
}

/** Unraid 7.3.2: a stand-in for the question.png it doesn't ship, in RAM (gone after a reboot) — ends the reload loop */
function clIconFallback(): array
{
    $risk = cleanupIconLoopRisk();
    if (!$risk['affected'] || !$risk['fallback_missing']) {
        throw new Problem('cleanup_icon_fallback_not_needed');
    }
    $src = clIconStandIn() ?? throw new Problem('cleanup_icon_fallback_failed', ['path' => CL_DM_FALLBACK]);
    $dir = dirname(CL_DM_FALLBACK);
    $tmp = "$dir/.question.png." . getmypid();
    if (!is_dir($dir) || !@copy($src, $tmp) || !@chmod($tmp, 0644) || !@rename($tmp, CL_DM_FALLBACK)) {
        @unlink($tmp);
        throw new Problem('cleanup_icon_fallback_failed', ['path' => CL_DM_FALLBACK]);
    }
    logLine("Dustdevil put a stand-in for Unraid's missing question.png in place (from $src; RAM, gone after a reboot)");
    return ['ok' => true, 'state' => clScan()];
}

// ===================================================================== checks

function clChecks(): array
{
    $s = $GLOBALS['clState'] ?? clScan();
    $out = [];
    if ($s['docker']['enabled'] ?? true) {
        $out[] = finding('docker', 'required', $s['docker']['ok'] ?? null, [], 'docker');
    }
    $old = array_filter($s['trash']['runs'] ?? [], fn ($r) => !$r['purging'] && $r['time'] < time() - CL_FRESH_DAYS * 86400);
    if ($old) {
        $oldest = min(array_column($old, 'time'));
        $bytes = array_sum(array_map(fn ($r) => (int) $r['bytes'], $old));
        $out[] = finding('trash_old', 'recommended', false,
            ['n' => count($old), 'days' => intdiv(time() - $oldest, 86400), 'size' => clHuman($bytes)], '#/cleanup/tidy');      // her storeroom is in «Tidying up»
    } else {
        // storerooms on sleeping disks aren't looked at: nothing seen there is «couldn't check», never ✓ (truth review T14)
        $out[] = finding('trash_old', 'recommended', ($s['trash']['asleep'] ?? []) ? null : true, ['n' => 0, 'days' => 0, 'size' => ''], '#/cleanup/tidy');
    }
    return [...$out, ...clPoolGoneChecks($s['flash'] ?? null), ...clSnapOnlyChecks($s['snaponly'] ?? null), ...clSnapKeptChecks($s['snaponly'] ?? null)];
}

const CL_SNAPONLY_MIN   = 100 * 1024 * 1024;   // what the snapshots must hold to be worth a word
const CL_SNAPONLY_REFER = 8 * 1024 * 1024;     // a live folder above this holds something (an empty dataset: ~100 KB)
const CL_SNAPONLY_WALK  = 5000;                // entries looked at to call a folder empty (more: not empty)

/**
 * Shares whose live folder on a ZFS pool is empty (or not mounted) while their snapshots there still hold space — e.g.
 * the mover took everything to the array, or the user emptied the share, and the snapshots of a plan or a backup run keep
 * the old files. One `zfs list -d 1` of the awake pools (a sleeping pool is never asked: `asleep` lists it, nothing is
 * known of it), the share's dataset `<pool>/<share>` only: the office's own share, the partners' copies
 * (`<pool>/UnraidSecretaryOffice-partners`) and backup places (anything called «backup») never. A folder counts as empty
 * when it holds nothing but empty folders (looked at only below CL_SNAPONLY_REFER). Read only: she never deletes a snapshot.
 * `kept` (2026-10-21): such an empty share dataset whose snapshots hold less, which Ms. Moverelli's run left standing
 * because of them (moverelliKept(), the Smart Mover's status — only while she is hired, as her next run removes it once
 * they are gone): still there and empty by the same look, its snapshots counted by one more `zfs list` of just those.
 * $host: tests only — pools [awake, asleep], zfs (callable), shares (names), known (bool), kept (dataset => time).
 *
 * @return array{list: list<array{share:string, pool:string, dataset:string, snaps:int, mounted:bool}>, asleep: list<string>,
 *               kept: list<array{share:string, pool:string, dataset:string, snaps:int, n:int}>}
 */
function clSnapOnlyShares(?array $host = null): array
{
    $host ??= $GLOBALS['clSnapOnlyHost'] ?? [];
    $none = ['list' => [], 'asleep' => [], 'kept' => []];
    if (!($host['known'] ?? officeSharesKnown())) {
        return $none;
    }
    $shares = array_flip(array_map('strval', $host['shares'] ?? array_keys(readCfg(OFFICE_SHARES_INI, true))));
    if (isset($host['pools'])) {
        [$awake, $asleep] = $host['pools'];
    } else {
        $zpool = bin('zpool');
        [$exit, $out] = $zpool ? run([$zpool, 'list', '-H', '-o', 'name'], 30) : [1, ''];
        $names = array_values(array_filter(array_map(fn ($f) => (string) ($f[0] ?? ''), $exit === 0 ? rows($out) : []),
            fn ($n) => (bool) preg_match(PARTNER_POOL_RE, $n)));
        $split = poolsBySleep($names);
        [$awake, $asleep] = [$split['awake'], $split['asleep']];
    }
    if (!$awake || !$shares) {
        return ['list' => [], 'asleep' => array_values($asleep), 'kept' => []];
    }
    $zfs = $host['zfs'] ?? function (array $args): array {
        $bin = bin('zfs');
        return $bin ? run(array_merge([$bin], $args), 60) : [127, ''];
    };
    $kept = $host['kept'] ?? (function_exists('moverelliKept') && in_array('moverelli', staffHired(), true) ? moverelliKept() : []);
    [$exit, $text] = $zfs(array_merge(['list', '-Hp', '-t', 'filesystem', '-o', 'name,refer,usedbysnapshots,mounted,mountpoint', '-d', '1'], $awake));
    $list = $held = [];
    foreach ($exit === 0 ? explode("\n", (string) $text) : [] as $line) {
        $f = explode("\t", rtrim($line, "\r"));
        if (count($f) < 5 || !ctype_digit($f[1]) || !ctype_digit($f[2]) || substr_count($f[0], '/') !== 1) {
            continue;
        }
        [$pool, $share] = explode('/', $f[0]);
        [$refer, $snaps, $mounted, $mp] = [(int) $f[1], (int) $f[2], $f[3] === 'yes', $f[4]];
        $big = $snaps >= CL_SNAPONLY_MIN;
        if (!in_array($pool, $awake, true) || !isset($shares[$share]) || (!$big && !isset($kept[$f[0]])) || $refer > CL_SNAPONLY_REFER
            || officeSkipWhy("/mnt/$pool/$share", $host['skip'] ?? null) !== null          // left out by the user: no hint about it
            || $share === BACKUP_OFFICE_SHARE || str_starts_with($share, BACKUP_OFFICE_SHARE) || $share === PARTNER_PARENT || stripos($share, 'backup') !== false) {
            continue;
        }
        if ($mounted && !clFolderEmpty($mp)) {
            continue;
        }
        if ($big) {
            $list[] = ['share' => $share, 'pool' => $pool, 'dataset' => $f[0], 'snaps' => $snaps, 'mounted' => $mounted];
        } else {
            $held[$f[0]] = ['share' => $share, 'pool' => $pool, 'dataset' => $f[0], 'snaps' => $snaps, 'n' => 0];
        }
    }
    usort($list, fn ($a, $b) => $b['snaps'] <=> $a['snaps']);
    if ($held) {
        // which of them snapshots still hold (usedbysnapshots is 0 for snapshots of an empty dataset)
        [$exit, $text] = $zfs(array_merge(['list', '-H', '-t', 'snapshot', '-o', 'name', '-d', '1'], array_keys($held)));
        foreach ($exit === 0 ? explode("\n", (string) $text) : [] as $line) {
            $ds = strstr(trim($line), '@', true);
            if ($ds !== false && isset($held[$ds])) {
                $held[$ds]['n']++;
            }
        }
    }
    $held = array_values(array_filter($held, fn ($x) => $x['n'] > 0));
    usort($held, fn ($a, $b) => strcmp($a['dataset'], $b['dataset']));
    return ['list' => $list, 'asleep' => array_values($asleep), 'kept' => $held];
}

/** Nothing but (empty) folders below $dir — up to CL_SNAPONLY_WALK entries, never through a link; more, or unreadable: not empty */
function clFolderEmpty(string $dir): bool
{
    if ($dir === '' || $dir[0] !== '/' || is_link($dir) || !is_dir($dir)) {
        return false;
    }
    $seen = 0;
    $todo = [$dir];
    while ($todo) {
        $d = array_pop($todo);
        $items = @scandir($d);
        if ($items === false) {
            return false;
        }
        foreach ($items as $x) {
            if ($x === '.' || $x === '..') {
                continue;
            }
            if (++$seen > CL_SNAPONLY_WALK) {
                return false;
            }
            $path = "$d/$x";
            if (is_link($path) || !is_dir($path)) {
                return false;
            }
            $todo[] = $path;
        }
    }
    return true;
}

/**
 * The Team Lead's hint from her last tour: an empty share whose snapshots still hold space (recommended — nothing is
 * wrong, space is just held), how much and where, with the way to Ms. Snapshotini's list by dataset. Her tour before
 * this look (no `snaponly`): nothing said. Sleeping pools are not judged.
 */
function clSnapOnlyChecks(?array $snap): array
{
    if (!is_array($snap) || !is_array($snap['list'] ?? null)) {
        return [];
    }
    $list = $snap['list'];
    // found on an awake pool: not yet; nothing found but a pool asleep (never asked): «couldn't check», never ✓ (truth review O10)
    $ok = $list ? false : (($snap['asleep'] ?? []) ? null : true);
    $total = array_sum(array_map(fn ($x) => (int) $x['snaps'], $list));
    $names = implode(', ', array_map(fn ($x) => "{$x['share']} ({$x['pool']}, " . clHuman((int) $x['snaps']) . ')', array_slice($list, 0, 8)));
    return [finding('snap_only', 'recommended', $ok, ['n' => count($list), 'shares' => $names, 'size' => clHuman($total)], '#/snapshot/datasets')];
}

/**
 * The Team Lead's hint from her last tour (2026-10-21): an empty share dataset Ms. Moverelli's run left standing because
 * snapshots hold it — which, and the way to Ms. Snapshotini; once they are gone, Ms. Moverelli's next run removes it.
 * Only a hint: an empty dataset may be wanted, and snapshotting one is Unraid's standard. Said only while one is there (its
 * head states the case — a hint has no «not yet» chip); none, or her tour before this look (no `kept`): nothing said.
 */
function clSnapKeptChecks(?array $snap): array
{
    $kept = is_array($snap) && is_array($snap['kept'] ?? null) ? $snap['kept'] : [];
    if (!$kept) {
        return [];
    }
    $names = implode(', ', array_map(fn ($x) => "{$x['share']} ({$x['pool']})", array_slice($kept, 0, 8)));
    return [finding('snap_kept', 'hint', false, ['n' => count($kept), 'shares' => $names], '#/snapshot/datasets')];
}

/**
 * A share whose settings name a pool Unraid has no more (Tower after a rebuild: the office's share on «big», Kopia got
 * «no medium found»): the office's own share as a must (the office writes there), any other as recommended — the share
 * and the pool named, the way out in Unraid's share settings. Nothing while her room isn't there (an older look).
 */
function clPoolGoneChecks(?array $flash): array
{
    if (!is_array($flash['list'] ?? null)) {
        return [];
    }
    $office = $others = [];
    foreach ($flash['list'] as $e) {
        foreach ((array) ($e['pool_gone'] ?? []) as $pool) {
            if ($e['name'] === BACKUP_OFFICE_SHARE) {
                $office[] = $pool;
            } else {
                $others[] = "{$e['name']} ({$pool})";
            }
        }
    }
    return [
        finding('office_share_pool', 'required', !$office, ['share' => BACKUP_OFFICE_SHARE, 'pool' => implode(', ', $office)], '#/cleanup/tidy/flash'),
        finding('share_pool', 'recommended', !$others, ['n' => count($others), 'shares' => implode(', ', $others)], '#/cleanup/tidy/flash'),
    ];
}

function clHuman(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    $x = (float) $bytes;
    while ($x >= 1024 && $i < count($units) - 1) {
        $x /= 1024;
        $i++;
    }
    return ($i ? number_format($x, 1, '.', '') : (string) $bytes) . ' ' . $units[$i];
}

// ===================================================================== background work

function clCacheFile(): string
{
    return DATA_DIR . '/cleanup/cache.json';
}

function clCache(): array
{
    if (!isset($GLOBALS['clCache'])) {
        $cache = readJson(clCacheFile()) ?? [];
        if (($cache['format'] ?? 1) !== CL_CACHE_FORMAT) {
            $cache = ['format' => CL_CACHE_FORMAT];       // measured differently before: measure again
        }
        $GLOBALS['clCache'] = $cache + ['flash' => null, 'sizes' => [], 'compose' => [], 'icons' => []];
    }
    return $GLOBALS['clCache'];
}

function clSaveCache(array $cache): void
{
    $GLOBALS['clCache'] = $cache;
    try {
        if (!is_dir(DATA_DIR . '/cleanup')) {
            @mkdir(DATA_DIR . '/cleanup', 0700);
        }
        writeAtomic(clCacheFile(), jsonEncode($cache), 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Dustdevil: ' . $e->getMessage());
    }
}

function clForgetSize(string $path): void
{
    $cache = clCache();
    unset($cache['sizes'][$path]);
    clSaveCache($cache);
}

/** Queue measuring a path unless its last measurement is younger than $ttl */
function clMeasureQueue(string $path, int $ttl): void
{
    $size = clCache()['sizes'][$path] ?? null;
    if ($size && time() - (int) ($size['at'] ?? 0) < $ttl) {
        return;
    }
    if (officeSkipWhy($path) !== null || !clSafe($path) || !is_dir($path)) {
        return;                         // a left-out place (skipplaces.php) is never walked: its size stays «not measured»
    }
    // files, bytes on disk (blocks: a sparse vdisk counts what it really takes) and newest change;
    // and the five newest files (by tab: time, 512-byte blocks, path)
    $awk = 'BEGIN{FS="\t"} {c++; s+=$2*512; t=int($1); if (t>m) m=t;'
         . ' for (i=1; i<=5; i++) if (!(i in T) || t>T[i]) { for (j=5; j>i; j--) if ((j-1) in T) { T[j]=T[j-1]; P[j]=P[j-1] } T[i]=t; P[i]=$3; break } }'
         . ' END{printf "%d\t%.0f\t%d\n", c, s, m; for (i=1; i<=5; i++) if (i in T) printf "%d\t%s\n", T[i], P[i]}';
    $nice = bin('ionice') ? ['nice', '-n', '10', 'ionice', '-c', '3'] : ['nice', '-n', '10'];
    clJobAdd('measure:' . $path, 'measure', [
        array_merge($nice, ['find', $path, '-xdev', '-type', 'f', '-printf', "%T@\t%b\t%P\n"]),
        ['awk', $awk],
    ], 3600);
}

/**
 * The flash search's pipeline: every text file of the flash (binary ones skipped by grep, the storerooms never), every
 * mention of /mnt cut to what clTopRefs() reads — /mnt/<disk or user>/<share>/<first level> — and each one once per file,
 * at most CL_FLASH_PER_FILE per file (a file over that gets a line «#cut:<file>»: the search is partial). A mirrored
 * syslog or a mover's list of a million episodes is a few lines here, not a million — nothing is left out, nothing grows.
 */
function clFlashSearch(string $root): array
{
    $awk = '{ i = index($0, ":/mnt/"); if (!i) next; f = substr($0, 1, i - 1); m = substr($0, i + 1); j = index(m, ":"); if (j) m = substr(m, 1, j - 1);'
         . ' n = split(m, p, "/"); k = "/" p[2]; for (x = 3; x <= n && x <= 5; x++) k = k "/" p[x];'
         . ' if ((f, k) in s) next; if (c[f] >= per) { if (!(f in cut)) { cut[f] = 1; print "#cut:" f } next } s[f, k] = 1; c[f]++; print f ":" k }';
    return [
        ['grep', '-roIH', '--exclude-dir=' . CL_TRASH, '--exclude-dir=' . CL_TRASH_OLD, '--exclude-dir=' . CL_LEGACY, '-e', '/mnt/[^"<>[:space:]]*', '--', $root],
        ['awk', '-v', 'per=' . CL_FLASH_PER_FILE, $awk],
    ];
}

/** A file on the flash whose mentions are only «mentioned»: a log, or larger than a settings file gets (CL_FLASH_FILE_MAX) */
function clFlashBulky(string $file): bool
{
    foreach (CL_FLASH_BULKY as $glob) {
        if (fnmatch($glob, basename($file), FNM_CASEFOLD)) {
            return true;
        }
    }
    clearstatcache(true, $file);
    return (int) @filesize($file) > CL_FLASH_FILE_MAX;
}

/** $first: purges and the flash search don't wait behind measurements; $extra goes along to clJobDone() ('max': fewer bytes than CL_JOB_OUT_MAX) */
function clJobAdd(string $key, string $type, array $pipeline, int $timeout, bool $first = false, array $extra = []): void
{
    $jobs = &$GLOBALS['clJobs'];
    if (isset($jobs['running'][$key]) || isset($jobs['queue'][$key])) {
        return;
    }
    $job = ['key' => $key, 'type' => $type, 'pipeline' => $pipeline, 'timeout' => $timeout, 'first' => $first] + $extra;
    $jobs['queue'] = $first ? [$key => $job] + $jobs['queue'] : $jobs['queue'] + [$key => $job];
}

function clJobsTick(): void
{
    $jobs = &$GLOBALS['clJobs'];
    if (!$jobs['running'] && !$jobs['queue']) {
        return;
    }
    $changed = false;
    foreach ($jobs['running'] as $key => $job) {
        $cut = clJobPull($jobs['running'][$key]);          // what it printed so far, never more than its limit
        if ($job['type'] === 'purge') {
            clPurgeProgress($jobs['running'][$key]);       // its count so far into her record (only its last line kept)
        }
        $job = $jobs['running'][$key];
        $alive = false;
        foreach ($job['procs'] as $i => $p) {
            if ($job['exit'][$i] !== null) {
                continue;
            }
            $st = proc_get_status($p);
            if ($st['running']) {
                $alive = true;
            } else {
                $jobs['running'][$key]['exit'][$i] = $st['exitcode'];
            }
        }
        $took = isset($job['began']) ? (hrtime(true) - $job['began']) / 1e9 : time() - $job['since'];       // the clock set anew ends no job
        $killed = $alive && !$cut && $job['timeout'] && $took > $job['timeout'];
        if ($alive && !$killed && !$cut) {
            continue;
        }
        foreach ($job['procs'] as $p) {
            if ($killed || $cut) {
                proc_terminate($p, 9);              // at its limit or its time: the whole pipeline stops
            }
        }
        if (!$killed && !$cut) {
            clJobPull($jobs['running'][$key], true);       // the rest it left in the pipe
        }
        @fclose($jobs['running'][$key]['pipe']);
        foreach ($job['procs'] as $p) {
            proc_close($p);
        }
        $done = $jobs['running'][$key];
        unset($jobs['running'][$key]);                 // first: what follows may ask whether it still runs (clPruneEnd())
        clJobDone($done, $killed);
        $changed = true;
    }
    if (!empty($GLOBALS['clIconNext'])) {
        unset($GLOBALS['clIconNext']);
        if (!empty($GLOBALS['clRaw']['icons']) && runDirRoom()) {
            clIconQueue($GLOBALS['clRaw']['icons'], false);       // the next CL_ICON_BATCH, if any are left
        }
    }
    $limit = CL_PARALLEL;
    foreach ($jobs['queue'] as $key => $job) {
        $busy = count(array_filter($jobs['running'], fn ($j) => !$j['first']));
        if (!$job['first'] && $busy >= $limit) {
            continue;
        }
        if (!in_array($job['type'], ['purge', 'prune'], true) && !runDirRoom()) {
            continue;                                // the RAM folder is over its budget or /run nearly full: waits (lib/rundir.php)
        }
        unset($jobs['queue'][$key]);
        $started = clJobStart($job);
        if ($started) {
            $jobs['running'][$key] = $started;
        } elseif ($job['type'] === 'measure') {
            $cache = clCache();
            $cache['sizes'][substr($key, 8)] = ['at' => time(), 'error' => true];
            clSaveCache($cache);
        } elseif ($job['type'] === 'prune') {
            clPruneEnd(['how' => 'failed', 'detail' => null], false);
        } elseif ($job['type'] === 'df') {
            clDfDone(substr($key, 3), '', false);
        }
        $changed = true;
    }
    if ($changed && isset($GLOBALS['clRaw'])) {
        clWrite(clBuild());
    }
}

/** How many bytes of a job's output the agent keeps: its own 'max', never more than CL_JOB_OUT_MAX */
function clJobMax(array $job): int
{
    return max(1, min(CL_JOB_OUT_MAX, (int) ($job['max'] ?? CL_JOB_OUT_MAX)));
}

/**
 * Starts a pipeline (no shell): each command's output goes into the next one, the last one's into a pipe the agent reads
 * from its tick (clJobPull()) — no file anywhere, in RAM or elsewhere (2026-11-19: 1.94 wrote it into the RAM folder on
 * /run, a user's filled it). The agent keeps at most clJobMax() bytes; a job that prints more is stopped there.
 */
function clJobStart(array $job): ?array
{
    $env = ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root'];
    $procs = [];
    $in = ['file', '/dev/null', 'r'];
    $n = count($job['pipeline']);
    $pipe = null;
    foreach ($job['pipeline'] as $i => $cmd) {
        $last = $i === $n - 1;
        $pipes = [];
        $p = @proc_open($cmd, [0 => $in, 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', $env);
        if (is_resource($in)) {
            fclose($in);                         // the next command has it now
        }
        if (!is_resource($p)) {
            foreach ($procs as $q) {
                proc_terminate($q, 9);
                proc_close($q);
            }
            logLine("Dustdevil could not start {$job['key']}");
            return null;
        }
        $procs[] = $p;
        if ($last) {
            $pipe = $pipes[1];
            stream_set_blocking($pipe, false);
        }
        $in = $last ? null : $pipes[1];
    }
    if ($job['type'] === 'purge') {
        clPurgeNote(substr($job['key'], 6), 'begin', proc_get_status($procs[0])['pid'], is_int($job['bytes'] ?? null) ? $job['bytes'] : null);
    } elseif ($job['type'] === 'prune') {
        clPruneNote($job, proc_get_status($procs[0])['pid']);
    }
    return $job + ['procs' => $procs, 'exit' => array_fill(0, $n, null), 'pipe' => $pipe, 'buf' => '', 'cut' => false, 'since' => time(), 'began' => hrtime(true), 'noted' => hrtime(true)];
}

/** A run emptied for good in the background: rm -v, its names counted (CL_PURGE_COUNT) for her record; $bytes: her measurement */
function clPurgeJob(string $path, ?int $bytes): void
{
    clJobAdd("purge:$path", 'purge', [['rm', '-rfv', '--', $path], ['awk', CL_PURGE_COUNT]], 0, true, ['bytes' => $bytes]);
}

/** The count a purge's output ends with so far (its last whole line), or null */
function clPurgeCount(string $buf): ?int
{
    $lines = explode("\n", rtrim($buf, "\n"));
    $last = trim((string) end($lines));
    return ctype_digit($last) && strlen($last) < 16 ? (int) $last : null;
}

/** While a purge runs: only its last line kept (the count), a new count noted every CL_PURGE_EVERY s (monotonic clock) */
function clPurgeProgress(array &$job): void
{
    $buf = (string) ($job['buf'] ?? '');
    $nl = strrpos(rtrim($buf, "\n"), "\n");
    $job['buf'] = $nl === false ? $buf : substr($buf, $nl + 1);
    $n = clPurgeCount($job['buf']);
    $since = hrtime(true) - (int) ($job['noted'] ?? 0);
    if ($n !== null && (($n !== ($job['noted_n'] ?? null) && $since >= CL_PURGE_EVERY * 1_000_000_000) || $since >= 3600 * 1_000_000_000)) {
        $job['noted'] = hrtime(true);           // a new count, or an hour on (her line stays younger than CL_PURGE_KEEP)
        $job['noted_n'] = $n;
        clPurgeNote(substr($job['key'], 6), 'count', $n);
    }
}

/**
 * Her purge in her record for the Night Watchman (CL_PURGE_RECORD, his watchmanFlowPurges()): $do «begin» ($n: the rm's
 * pid, $bytes: her measurement), «count» or «end» ($n: the names removed so far). Lines she doesn't know the shape of are
 * dropped, so is one not written for CL_PURGE_KEEP (`at`); the newest CL_PURGE_NOTES kept. Never throws: the record only
 * spares him a false alarm.
 */
function clPurgeNote(string $path, string $do, int $n, ?int $bytes = null, ?string $file = null): void
{
    $file ??= RUN_DIR . '/' . CL_PURGE_RECORD;
    $now = time();
    $old = is_link($file) ? null : readJson($file);
    $list = [];
    foreach (is_array($old['purges'] ?? null) ? $old['purges'] : [] as $e) {
        if (is_array($e) && is_string($e['path'] ?? null) && is_int($e['started'] ?? null) && is_int($e['pid'] ?? null) && is_int($e['files'] ?? null)
            && is_int($e['at'] ?? null) && $e['at'] > $now - CL_PURGE_KEEP && (($e['finished'] ?? null) === null || is_int($e['finished']))
            && (($e['bytes'] ?? null) === null || is_int($e['bytes']))) {
            $list[] = ['path' => $e['path'], 'started' => $e['started'], 'finished' => $e['finished'] ?? null, 'pid' => $e['pid'],
                       'files' => $e['files'], 'bytes' => $e['bytes'] ?? null, 'at' => $e['at']];
        }
    }
    if ($do === 'begin') {
        $list = array_values(array_filter($list, fn ($e) => $e['path'] !== $path || $e['finished'] !== null));
        $list[] = ['path' => $path, 'started' => $now, 'finished' => null, 'pid' => $n, 'files' => 0, 'bytes' => $bytes, 'at' => $now];
    } else {
        foreach ($list as $i => $e) {
            if ($e['path'] === $path && $e['finished'] === null) {
                $list[$i] = ['files' => max($e['files'], $n), 'at' => $now] + ($do === 'end' ? ['finished' => $now] : []) + $e;
            }
        }
    }
    try {
        @mkdir(dirname($file), 0700, true);
        writeAtomic($file, jsonEncode(['v' => 1, 'purges' => array_slice($list, -CL_PURGE_NOTES)]) . "\n", 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Dustdevil could not note her purge for the Night Watchman: ' . $e->getMessage());
    }
}

/**
 * What a running job printed since the last look, into its buffer — never more than clJobMax() + 1 bytes kept; true when it
 * printed more (it is stopped then). $rest: after its end, what is still in the pipe up to its end (a second at most).
 */
function clJobPull(array &$job, bool $rest = false): bool
{
    $max = clJobMax($job);
    $pipe = $job['pipe'] ?? null;
    if (!is_resource($pipe)) {
        return (bool) ($job['cut'] ?? false);
    }
    $waits = $rest ? 20 : 0;                         // after its end: at most 20 × 50 ms for the last bytes (never blocks the tick)
    while (!$job['cut']) {
        $chunk = @fread($pipe, 65536);
        if ($chunk === false || $chunk === '') {
            if ($waits-- <= 0 || feof($pipe)) {
                break;
            }
            $r = [$pipe];
            $w = $e = null;
            @stream_select($r, $w, $e, 0, 50000);
            continue;
        }
        $job['buf'] .= $chunk;
        if (strlen($job['buf']) > $max) {
            $job['buf'] = substr($job['buf'], 0, $max + 1);
            $job['cut'] = true;
        }
    }
    return $job['cut'];
}

/**
 * A finished job's output: [text, cut] — never more than clJobMax() bytes; cut: the job printed more and was stopped
 * there (the text ends at its last whole line)
 */
function clJobRead(array $job): array
{
    $max = clJobMax($job);
    $text = (string) ($job['buf'] ?? '');
    if (empty($job['cut']) && strlen($text) <= $max) {
        return [$text, false];
    }
    $text = substr($text, 0, $max);
    $nl = strrpos($text, "\n");
    return [$nl === false ? '' : substr($text, 0, $nl + 1), true];
}

function clJobDone(array $job, bool $killed): void
{
    $key = $job['key'];
    [$text, $cut] = clJobRead($job);
    if ($job['type'] === 'prune') {
        clPruneEnd($cut ? ['how' => 'lost'] : clPruneResult($text, $killed));
        return;
    }
    if ($job['type'] === 'df') {
        clDfDone(substr($key, 3), $text, $killed);
        return;
    }
    $cache = clCache();
    $took = time() - $job['since'];
    if ($cut) {
        logLine(sprintf('Dustdevil stopped %s at its limit of %d KB (the result is partial)', $key, intdiv(clJobMax($job), 1024)));
    }
    if ($job['type'] === 'flash') {
        $lines = [];
        $over = 0;
        foreach (explode("\n", $text) as $line) {
            if (str_starts_with($line, '#cut:')) {
                $over++;                                        // a file naming more places than CL_FLASH_PER_FILE
                continue;
            }
            $at = strpos($line, ':/mnt/');
            if ($at !== false) {
                $lines[] = [substr($line, 0, $at), rtrim(preg_replace('/:.*$/', '', substr($line, $at + 1)), '/\'),;')];
            }
        }
        // grep: 0 found, 1 nothing found, 2 some files unreadable — all fine as long as it wasn't stopped or cut
        $why = $killed ? 'time' : ($cut ? 'limit' : ($over ? 'file' : null));
        $bulky = [];
        foreach (array_unique(array_column($lines, 0)) as $file) {
            if (clFlashBulky($file)) {
                $bulky[] = $file;                           // a log, a long list: «mentioned» there, never «in use»
            }
        }
        $cache['flash'] = ['at' => time(), 'ok' => $why === null, 'partial' => $why, 'lines' => $lines, 'bulky' => $bulky];
        logLine(sprintf('Dustdevil searched the flash: %d mentions of /mnt in %d s%s', count($lines), $took,
                        ['time' => ' (stopped, too slow: partial)', 'limit' => ' (partial: limit reached)', 'file' => " (partial: $over files name too many places)"][$why] ?? ''));
    } elseif ($job['type'] === 'measure') {
        $path = substr($key, 8);
        $rows = explode("\n", trim($text));
        $head = explode("\t", (string) array_shift($rows));
        if (count($head) >= 3 && ctype_digit($head[0])) {
            $top = [];
            foreach ($rows as $r) {
                $f = explode("\t", $r, 2);
                if (count($f) === 2 && ctype_digit($f[0])) {
                    $top[] = [(int) $f[0], $f[1]];
                }
            }
            $cache['sizes'][$path] = ['at' => time(), 'files' => (int) $head[0], 'bytes' => (int) $head[1], 'newest' => (int) $head[2],
                                      'top' => $top, 'partial' => $killed || $cut || ($job['exit'][0] ?? 0) !== 0, 'seconds' => $took];
        } else {
            $cache['sizes'][$path] = ['at' => time(), 'error' => true];
        }
    } elseif ($job['type'] === 'strays') {
        // backups (the office's own, anything called backup) hold copies on purpose: never strays
        $paths = [];
        $skipped = [];
        foreach (explode("\n", trim($text)) as $p) {
            if ($p === '' || under($p, CL_TEMPLATES) || under($p, CL_FLASH . '/plugins/dockerMan/templates')) {
                continue;
            }
            if (preg_match('#^/mnt/[^/]+/' . preg_quote(BACKUP_OFFICE_SHARE, '#') . '/#', $p) || preg_match('#/[^/]*backup[^/]*/#i', $p)) {
                $skipped[dirname($p)] = ($skipped[dirname($p)] ?? 0) + 1;
                continue;
            }
            $paths[] = $p;
        }
        // two searches (flash, pools): each keeps its own findings, together they are the list
        $which = substr($key, 7);
        $cache['strays']['found'][$which] = ['paths' => $paths, 'skipped' => $skipped, 'partial' => $killed || $cut];
        $all = array_values($cache['strays']['found']);
        $cache['strays']['partial'] = in_array(true, array_column($all, 'partial'), true);
        $skippedAll = array_merge(...array_column($all, 'skipped'));
        $cache['strays']['at'] = time();
        $cache['strays']['paths'] = array_values(array_unique(array_merge(...array_column($all, 'paths'))));
        $cache['strays']['skipped'] = array_sum($skippedAll);
        $cache['strays']['skipped_dirs'] = array_slice(array_keys($skippedAll), 0, 10);
        logLine(sprintf('Dustdevil looked for stray templates (%s): %d found, %d in backups left out (%d s)', $which, count($paths), array_sum($skipped), $took));
    } elseif ($job['type'] === 'icons') {
        // pictures checked the way Unraid's downloader will fetch them later
        $now = time();
        $good = 0;
        foreach (clIconFetchResults($text, $job['urls'], $job['dir']) as $url => $r) {
            $cache['icons'][$url] = ['at' => $now, 'ok' => $r['ok'], 'why' => $r['why']];
            $good += $r['ok'] ? 1 : 0;
        }
        foreach ($cache['icons'] as $url => $r) {
            if ($now - (int) ($r['at'] ?? 0) > 30 * 86400) {
                unset($cache['icons'][$url]);
            }
        }
        clIconTidy($job['dir']);
        logLine(sprintf('Dustdevil checked %d pictures: %d load (%d s)', count($job['urls']), $good, $took));
        $GLOBALS['clIconNext'] = true;                  // the next few right after this one (clJobsTick(), once saved)
    } elseif ($job['type'] === 'purge') {
        $path = substr($key, 6);
        clPurgeNote($path, 'end', clPurgeCount($text) ?? 0);       // ended (also when not all of it went): for the Night Watchman
        if (file_exists($path)) {
            $GLOBALS['clPurgeTries'][$path] = ($GLOBALS['clPurgeTries'][$path] ?? 0) + 1;
            logLine("Dustdevil could not empty $path completely");
        } else {
            logLine("Dustdevil emptied $path ($took s)");
            @rmdir(dirname($path));                // the trash root, if that was the last run
            clTrashEmptied($path);
        }
    }
    // forget measurements of what is gone
    foreach (array_keys($cache['sizes']) as $p) {
        if (!str_starts_with($p, '/mnt/') || clSafe($p)) {
            if (!file_exists($p)) {
                unset($cache['sizes'][$p]);
            }
        }
    }
    clSaveCache($cache);
}
