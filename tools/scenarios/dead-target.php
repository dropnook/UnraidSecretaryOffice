<?php
// The old server of the release test «server dead», the legs with a USB disk (README.md, «Server dead»): the disk made a backup
// target by the office's own code - the one the page's «Format…» and «Connect Kopia…» run -, in the test's data folder and below
// its own mount points, without an agent. Run by dead-old.sh as root; the disk was looked at by dead-disk.sh guard before.
//   php dead-target.php <tree> format <serial> <kopia|files> <mount root>                  prints the target's id
//   php dead-target.php <tree> repo <id> <container> <mount root>                          the repository's password on stdin
// Environment: OFFICE_DATA_DIR, OFFICE_RUN_DIR, OFFICE_TMP_DIR, OFFICE_INBOX_DIR. Exit 0 done, 1 refused or failed (why on stderr).
declare(strict_types=1);

[, $tree, $do] = $argv;
$a = array_slice($argv, 3);
foreach (['OFFICE_DATA_DIR', 'OFFICE_RUN_DIR', 'OFFICE_TMP_DIR', 'OFFICE_INBOX_DIR'] as $e) {
    if (!str_starts_with((string) getenv($e), '/tmp/uso-dead-old/')) { fwrite(STDERR, "$e is not the test's\n"); exit(1); }      // never the data of the office that lives here
}
define('AGENT_LIBRARY_ONLY', 1);
define('OFFICE_WEB', "$tree/public");
require "$tree/agent/agent.php";

/** what came of the formatting, as the office's own journal has it */
function dead_format(string $serial, string $mode, string $root): string
{
    $GLOBALS['formatCtx'] = ['root' => $root];
    $GLOBALS['formatLaunch'] = static function (string $name, array $cmd) : void {};          // not through atd: run here, at once
    $rows = array_values(array_filter(backupTargetDisks([])['disks'], static fn(array $d): bool => ($d['serial'] ?? '') === $serial));
    if (count($rows) !== 1) { throw new RuntimeException('the office lists ' . count($rows) . ' disks with this serial number'); }
    $state = (string) ($rows[0]['verdict']['state'] ?? '');
    $id = (string) backupTargetFormat(['disk' => $rows[0]['key'], 'hint' => $rows[0]['hint'] ?? '', 'mode' => $mode, 'name' => 'Server dead', 'leftover_ok' => $state === 'leftover', 'wipe_uso' => $state === 'uso'])['id'];
    if (backupFormatJob([$id]) !== 0) { $j = backupFormatJournal($id) ?? []; throw new RuntimeException('formatting: ' . ($j['result'] ?? '?') . ' ' . ($j['stage'] ?? '') . ' ' . ($j['reason'] ?? '')); }
    return $id;
}
/** a new repository on it, its password the one on stdin */
function dead_repo(string $id, string $container, string $root): void
{
    $t = backupReadTargets()[$id] ?? throw new RuntimeException("no target $id");
    $found = houseContainers(true)[$container] ?? throw new RuntimeException("no container $container");
    $inspect = houseInspect($container) ?? throw new RuntimeException("$container does not say what it sees");
    $ctx = ['root' => $root];
    $info = advisorKopiaInfo($found, $inspect);
    $info['targets'] = targetMapping($inspect, $ctx);
    $in = officeInboxDir();
    if (!is_dir($in)) { mkdir($in, 0700, true); }
    $ref = bin2hex(random_bytes(16));
    $old = umask(0177);
    file_put_contents("$in/$ref.secret", json_encode(['password' => rtrim((string) fgets(STDIN), "\n")]));
    umask($old);
    advisorKopiaRepo(['mode' => 'create', 'target' => $id, 'secret_ref' => $ref], $in, ['name' => $container, 'image' => $found['image'], 'info' => $info, 'webui' => null, 'target' => $id, 'tinfo' => $t, 'usb_ctx' => $ctx]);
}

try {
    if ($do === 'format' && count($a) === 3 && in_array($a[1], ['kopia', 'files'], true)) { echo dead_format(...$a), "\n"; }
    elseif ($do === 'repo' && count($a) === 3) { dead_repo(...$a); }
    else { fwrite(STDERR, "dead-target.php <tree> format <serial> <kopia|files> <root> | <tree> repo <id> <container> <root>\n"); exit(1); }
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof Problem ? $e->key . ' ' . json_encode($e->params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $e->getMessage()) . "\n");
    exit(1);
}
