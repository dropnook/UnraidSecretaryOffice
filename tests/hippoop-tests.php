<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's operating table (agent/desks/hippocrash-op.php, src/hippocrash-stopped.php) — on made-up disks: files that carry what was recorded on real images (hippowhy-tests.php), a made-up /sys, /proc, /boot and /tmp. The
 * sheet's blocks run for real, word for word, in a shell that finds only a handful of commands and no name of a real disk (hippoPaste()). The same on virtual SCSI disks in a real Unraid: the lab (docs/DEVELOPMENT.md, «hippocrash»).
 *
 * Every refusal is asked with one thing changed on a disk that could be operated on, so each stands for its own check alone; every one of them also looks that no byte of any disk changed.
 */

const HIPPO_O_XFS = 'e254d34f-7e88-4236-9184-4cf7aab5ca31';
const HIPPO_O_ZFS = '5198487600417842525';

/** A server with one array disk (disk1, sdc: XFS) and one pool disk (tank, sdh: ZFS), examined while it ran, then stopped; whatever happens to it next is the test's */
final class HippoOpBench
{
    public HippoBench $b;
    public array $ini;
    public array $var = ['fsState' => 'Stopped', 'mdState' => 'STOPPED', 'sbEvents' => '53', 'sbUpdated' => '1798800000'];
    public array $ran = [];                     // the blocks that ran, word for word
    public array $before = [];                  // block => what happens right before it
    public array $instead = [];                 // block => [what in it, what instead]: a command that fails
    public array $writes = ['sdb' => 5, 'sdc' => 5, 'sdh' => 5];
    public int $told = 0;                       // blockdev --rereadpt's exit code
    public string $room;
    private array $nr = ['sdb' => 16, 'sdc' => 32, 'sdh' => 112];
    private array $kept = [];

    public function __construct(string $name, string $label = 'mbr', array $over = [], ?callable $running = null, private bool $full = false)              // full: the partition reaches to the disk's end
    {
        $this->b = $b = new HippoBench(hardeningTmp($name));
        foreach (['hippoOpDir', 'hippoOpLog', 'hippoOpLogCopy', 'hippoOpShell', 'hippoOpTell', 'hippoOpNext', 'hippoOpCopied', 'hippoOpFlash', 'hippoOpSettle'] as $k) {
            $this->kept[$k] = $GLOBALS[$k] ?? null;
        }
        $GLOBALS['hippoOpSettle'] = 0;          // Unraid has long read the disk anew (testHippoOpSettles)
        $t = $b->tmp;
        $this->room = "$t/room";
        foreach (['room/boot', 'room/tmp', 'proc/self', 'sys/module', 'ram'] as $d) {
            mkdir("$t/$d", 0700, true);
        }
        [$GLOBALS['hippoOpDir'], $GLOBALS['hippoOpLog'], $GLOBALS['hippoOpLogCopy'], $GLOBALS['hippoOpNext'], $GLOBALS['hippoOpCopied']] = ["$t/ram/op", "$t/flash/ops.json", "$t/ops-copy.json", null, null];
        hippoCommands("$t/cmds", $t);
        unlink("$t/cmds/date");                 // every backup a second later than the one before, without waiting for it
        file_put_contents("$t/cmds/date", "#!/bin/bash\n[ -e " . ($sec = escapeshellarg("$t/second")) . " ] || echo 100000 > $sec; N=\$(<$sec); echo \$(( N + 1 )) > $sec; echo 20270101-\$N\n");
        chmod("$t/cmds/date", 0700);
        $GLOBALS['hippoOpShell'] = fn (string $block): string => $this->shell($block);
        $GLOBALS['hippoOpTell'] = function (string $dev): int { $this->told === 0 && $this->kernel($dev); return $this->told; };
        $b->disk('sdb', hippoMakeMbr(64, 131008, 'par0'), [[1, 32768, HIPPO_T_SIZE - 32768]], 'ata-MODEL_SERIAL-parity');
        $this->put('sdc', 'xfs', 'ata-MODEL_SERIAL-disk1', $label, 64, 1);
        $this->put('sdh', 'zfs', 'ata-MODEL_SERIAL-tank', $label, 2048);
        $b->marks['sdc1'] = $b->marks['md1p1'] = [[0, 4, HIPPO_O_XFS]];
        $b->marks['sdh1'] = [[16384, 16, HIPPO_O_ZFS]];
        $b->say = array_fill_keys(['sdc', 'sdh'], ['about' => [0, '{"smartctl":{"exit_status":0}}']]);
        $this->ini = array_replace_recursive(array_diff_key(hippoBenchIni(), ['tank2' => 1]), ['tank' => ['uuid' => HIPPO_O_ZFS]], $over);
        $b->ini($this->ini);
        $running !== null && $running($this);
        $b->exam();
        $this->stop();
    }

    /** A disk that carries a recorded image in its only partition, under a table of either kind */
    public function put(string $dev, string $case, string $byid, string $label, int $first, int $md = 0): void
    {
        $x = hippoWhyImage($case);
        $size = $first * 512 + $x['size'] + ($this->full ? 0 : 2 * HIPPO_MIB - $first * 512 % HIPPO_MIB);
        $ends = $label === 'mbr' ? hippoMakeMbr($first, intdiv($x['size'], 512), substr(md5($dev), 0, 4)) : hippoMakeGpt([[$first, $first + intdiv($x['size'], 512) - 1]], $size, 512, $dev);
        $this->b->disk($dev, $ends, [[1, $first * 512, $x['size']]], $byid, $size);
        $md > 0 && $this->b->md($md, $dev, $first * 512, $x['size']);
        $this->b->write("{$dev}1", 0, $x['start']);
        $this->b->write("{$dev}1", $x['size'] - strlen($x['end']), $x['end']);
        array_map(fn (array $m) => $this->b->write("{$dev}1", ...$m), $x['more']);
        $this->numbers($dev);
    }

    /** The kernel's own files for a disk that the bench doesn't make: its numbers, and how often it was written to */
    private function numbers(string $dev): void
    {
        foreach (["lab/block/$dev", ...array_map(fn (string $d): string => 'lab/block/' . $dev . '/' . basename($d), glob("{$this->b->tmp}/lab/block/$dev/{$dev}*", GLOB_ONLYDIR) ?: [])] as $i => $d) {
            file_put_contents("{$this->b->tmp}/$d/dev", "8:" . ($this->nr[$dev] + $i) . "\n");
            $i > 0 && !file_exists("{$this->b->tmp}/lab/block/" . basename($d)) && symlink("$dev/" . basename($d), "{$this->b->tmp}/lab/block/" . basename($d));
        }
        file_put_contents("{$this->b->tmp}/lab/block/$dev/stat", "  10 0 80 1 {$this->writes[$dev]} 0 40 1 0 2 2\n");
    }

    /** The kernel reads the table of this disk as it stands there now */
    public function kernel(string $dev): void
    {
        [$f] = $this->b->at[$dev];
        $size = (int) filesize($f);
        $t = hippoTable((string) file_get_contents($f, false, null, 0, HIPPO_MIB), (string) file_get_contents($f, false, null, $size - HIPPO_MIB, HIPPO_MIB), $size, 512);
        array_map('unlink', array_filter(glob("{$this->b->tmp}/lab/block/$dev*") ?: [], 'is_link'));
        $this->b->kernel($dev, $t['parts'] ?? [], $size);
        $this->numbers($dev);
    }

    /** The array runs again: md has its disk, and his look beside it */
    public function up(): void
    {
        $this->b->md(1, 'sdc', 32768, hippoWhyImage('xfs')['size']);
        $GLOBALS['hippoPaths'] = $this->b->paths() + $GLOBALS['hippoPaths'];
        $this->b->ini($this->ini);
    }

    public function stop(): void
    {
        $t = $this->b->tmp;
        exec('rm -rf ' . escapeshellarg("$t/lab/block") . '/md*');
        foreach (['sdc', 'sdh'] as $d) {
            $this->kernel($d);
        }
        $this->again();
        file_put_contents("$t/proc/swaps", "Filename\t\t\t\tType\t\tSize\t\tUsed\t\tPriority\n");
        file_put_contents("$t/proc/self/mountinfo", "22 1 0:2 / / rw shared:1 - rootfs rootfs rw\n");
        file_put_contents("$t/op-zpool", "#!/bin/bash\necho 'no pools available'\n");
        chmod("$t/op-zpool", 0700);
        $GLOBALS['hippoPaths'] = ['sys' => "$t/sys", 'proc' => "$t/proc", 'boot' => "{$this->room}/boot", 'tmp' => "{$this->room}/tmp", 'zpool' => "$t/op-zpool"] + $this->b->paths();
    }

    /** disks.ini and var.ini as the test has them now */
    public function again(): void
    {
        $this->b->ini($this->ini, $this->var);
    }

    public function kind(string $block): string
    {
        return match (true) {
            str_contains($block, 'base64 -d') => 'table',
            str_contains($block, 'SAVE=') => 'save',
            str_contains($block, 'dd if=$GOOD-start of=$DISK') => 'write',
            str_contains($block, 'dd if=$START of=$DISK') => 'undo',
            default => 'look',
        };
    }

    private function shell(string $block): string
    {
        $kind = $this->kind($block);
        $this->ran[] = [$kind, $block];
        isset($this->before[$kind]) && $this->before[$kind]($this);
        $t = $this->b->tmp;
        $text = strtr(isset($this->instead[$kind]) ? str_replace($this->instead[$kind][0], $this->instead[$kind][1], $block) : $block,
            ["$t/" => "$t/", '/dev/disk/by-id/' => "$t/dev/by-id-", '/dev/null' => "{$this->room}/null", '/tmp/' => "{$this->room}/tmp/", '/boot/' => "{$this->room}/boot/", 'conv=fdatasync' => 'conv=fdatasync,notrunc']);
        foreach (['parity' => 'sdb', 'disk1' => 'sdc', 'tank' => 'sdh'] as $n => $dev) {
            @unlink("$t/dev/by-id-ata-MODEL_SERIAL-$n");
            symlink($dev, "$t/dev/by-id-ata-MODEL_SERIAL-$n");
        }
        if (preg_match('#/dev/|/proc/|/mnt/|/boot\b|of=/|(?<![\w$/])/tmp/#', str_replace(["{$this->room}/", "$t/"], '', $text))) {
            return 'refused';
        }
        $out = implode("\n", hippoPaste($text, $t, "$t/cmds"));
        array_map('unlink', glob("$t/dev/by-id-*") ?: []);
        return $out;
    }

    /** The job, run through here: what it said */
    public function job(string ...$args): array
    {
        $this->ran = [];
        hippoOpJob($args, $GLOBALS['hippoPaths']);
        return array_diff_key(hippoOpKept('look')['said'] ?? [], ['at' => 1]);
    }

    /** What his page would show of a place */
    public function shown(string $name): array
    {
        return array_column(hippoOpState($GLOBALS['hippoPaths'])['disks'], null, 'name')[$name] ?? [];
    }

    /** Looked at, then written: the click of a user who saw the page */
    public function operate(string $name): array
    {
        $this->job('look');
        return $this->job('write', $name, "MODEL_SERIAL-$name", (string) ($this->shown($name)['look']['seen'] ?? str_repeat('0', 64)));
    }

    public function sum(): array
    {
        return hippoWhySums($this->b);
    }

    public function kinds(): array
    {
        return array_column($this->ran, 0);
    }

    /** What happened to a disk's table. zero · foreign: another tool's GPT over it, one partition from 1 MiB · mbr: an MBR of somebody else's · front, end: only that one of a GPT's copies */
    public function accident(string $dev, string $what, bool $told = true): void
    {
        $size = (int) filesize($this->b->at[$dev][0]);
        $gpt = fn (): array => hippoMakeGpt([[2048, intdiv($size, 512) - 8192]], $size, 512, 'somebody');         // it ends before the file system does, as a tool's does that leaves room for the GPT's second copy
        $tail = fn (string $end) => $this->b->write($dev, $size - 33 * 512, substr($end, -33 * 512));
        match ($what) {
            'zero' => [$this->b->write($dev, 0, str_repeat("\0", 32768)), $tail(str_repeat("\0", HIPPO_MIB))],
            'foreign' => [$this->b->write($dev, 0, substr($gpt()[0], 0, 17408)), $tail($gpt()[1])],
            'mbr' => $this->b->write($dev, 0, substr(hippoMakeMbr(2048, 400000, 'evil')[0], 0, 512)),
            'front' => $this->b->write($dev, 512, str_repeat("\0", 16896)),
            'end' => $tail(str_repeat("\0", HIPPO_MIB)),
        };
        $told && $this->kernel($dev);           // not told: the kernel keeps the partitions it had, as it does while one of them is in use
    }

    public function close(): void
    {
        foreach ($this->kept as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        $this->b->close();
    }
}

/** hippoBenchServer()'s disks.ini, without its disks */
function hippoBenchIni(): array
{
    $d = fn (string $n, string $dev, string $type, array $more = []): array => $more + ['name' => $n, 'device' => $dev, 'id' => "MODEL_SERIAL-$n", 'idSb' => "MODEL_SERIAL-$n", 'deviceSb' => "{$dev}1", 'size' => '65536', 'rotational' => '1',
        'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => $type, 'transport' => 'ata'];
    return ['parity' => $d('parity', 'sdb', 'Parity'), 'disk1' => $d('disk1', 'sdc', 'Data', ['fsType' => 'xfs', 'fsStatus' => 'Mounted']), 'tank' => $d('tank', 'sdh', 'Cache', ['fsType' => 'zfs', 'fsStatus' => 'Mounted'])];
}

/** The operation and its way back, on both kinds of table, an array disk and a pool's, after every accident: the sheet's blocks word for word, the disk as it was, and as it was before he came */
function testHippoOpWrites(): void
{
    $dev = ['disk1' => 'sdc', 'tank' => 'sdh'];
    foreach (['mbr' => ['zero' => 'gone', 'foreign' => 'other'], 'gpt' => ['zero' => 'gone', 'foreign' => 'other', 'mbr' => 'other', 'front' => 'front', 'end' => 'end']] as $label => $accidents) {
        $o = new HippoOpBench("hippo-op-$label", $label);
        try {
            $whole = $o->sum();
            foreach ($dev as $name => $d) {
                $at = "hippo op: $label, $name";
                same("$at: nothing happened to it: he says so, and does nothing", [['no' => 'ok', 'do' => 'write', 'name' => $name, 'id' => "MODEL_SERIAL-$name"], [], 'ok', null], [$o->operate($name), $o->kinds(), $o->shown($name)['look']['state'] ?? null, $o->shown($name)['look']['no'] ?? null]);
                foreach ($accidents as $what => $state) {
                    $o->accident($d, $what);
                    $ill = $o->sum();
                    $front = md5((string) file_get_contents($o->b->at[$d][0], false, null, 0, strlen(hippoTableRaw(hippoOpRecord()["MODEL_SERIAL-$name"]['table'], (int) filesize($o->b->at[$d][0]))[0])));
                    $blocks = array_column(hippoSheet(hippoOpRecord()["MODEL_SERIAL-$name"]), 1);
                    $said = $o->operate($name);
                    $op = hippoOps()[0] ?? [];
                    same("$at, $what: written back, and told to the kernel", [null, 'ok', $state, $label, $name === 'disk1' && ($label === 'mbr' || in_array($what, ['foreign', 'mbr'], true))], [$said['no'] ?? null, $op['phase'] ?? null, $op['stood'] ?? null, $op['label'] ?? null, $op['parity'] ?? null]);
                    same("$at, $what: with the sheet's four blocks, word for word, in their order, and the one that writes asks once more first", array_map(fn (string $b): string => str_contains($b, "\ndd if=\$GOOD-start of=\$DISK ") ? hippoOpGuarded($b, $GLOBALS['hippoPaths']) : $b, $blocks), array_column($o->ran, 1));
                    // what a foreign GPT left behind an MBR's partition is nobody's: it stays, and it is no table without its front
                    $now = $o->sum();
                    $size = (int) filesize($o->b->at[$d][0]);
                    $label === 'mbr' && $what === 'foreign' ? $o->b->write($d, $size - 33 * 512, str_repeat("\0", 33 * 512)) : null;
                    same("$at, $what: the disk is byte for byte what it was before the accident, and no other was touched", $whole, $o->sum());
                    $label === 'mbr' && $what === 'foreign' ? $o->b->write($d, $size - 33 * 512, substr(hippoMakeGpt([[2048, intdiv($size, 512) - 8192]], $size, 512, 'somebody')[1], -33 * 512)) : null;
                    same("$at, $what: … put back as it is now, for the next question", $now, $o->sum());
                    same("$at, $what: the page then: in order, and the kernel has exactly its partition", ['ok', false], [$o->shown($name)['look']['state'] ?? null, $o->shown($name)['look']['old'] ?? null]);
                    $pub = hippoOpState($GLOBALS['hippoPaths'])['ops'][0];
                    same("$at, $what: … what stood there lies in /boot, whole, one file for each end written", [$label === 'gpt' ? 2 : 1, $front], [count($pub['files']), md5_file("{$o->room}/boot/{$pub['files'][0]}")]);
                    same("$at, $what: … and it can be taken back", null, $pub['undo']);
                    $said = $o->job('undo', $op['op']);
                    same("$at, $what: taken back: the whole disk is what it was before he came", [null, 'undone', true, $ill], [$said['no'] ?? null, hippoOps()[0]['phase'], hippoOps()[0]['told'] ?? null, $o->sum()]);
                    same("$at, $what: … and not twice", ['undo_nothing', $ill], [$o->job('undo', $op['op'])['no'] ?? null, $o->sum()]);
                    // healed for the next accident
                    $o->b->write($d, 0, substr(hippoTableRaw(hippoOpRecord()["MODEL_SERIAL-$name"]['table'], $size)[0], 0, 32768));
                    $o->b->write($d, $size - 33 * 512, $label === 'gpt' ? substr(hippoTableRaw(hippoOpRecord()["MODEL_SERIAL-$name"]['table'], $size)[1], -33 * 512) : str_repeat("\0", 33 * 512));
                    $o->kernel($d);
                    same("$at, $what: (the bench itself is healed)", $whole, $o->sum());
                }
            }
            same("hippo op: $label: nothing of his stays in /tmp", [], glob("{$o->room}/tmp/*"));
        } finally {
            $o->close();
        }
    }
}

/** Every reason not to: one thing changed on a disk that could be operated on; the block that writes never runs and no disk changes */
function testHippoOpNo(): void
{
    $sdc = fn (HippoOpBench $o): string => "{$o->b->tmp}/lab/block/sdc";
    $proc = function (HippoOpBench $o, array $fd, string $mounts = ''): void {
        mkdir("{$o->b->tmp}/proc/4711/fd", 0700, true);
        mkdir("{$o->b->tmp}/proc/4711/ns", 0700, true);
        symlink('mnt:[4026532999]', "{$o->b->tmp}/proc/4711/ns/mnt");
        file_put_contents("{$o->b->tmp}/proc/4711/mountinfo", $mounts);
        foreach ($fd as $i => $to) {
            symlink($to, "{$o->b->tmp}/proc/4711/fd/$i");
        }
    };
    $file = function (HippoOpBench $o, string $f, string $text): void { @mkdir(dirname("{$o->b->tmp}/$f"), 0700, true); file_put_contents("{$o->b->tmp}/$f", $text); };
    $record = function (HippoOpBench $o, callable $f): void { $x = json_decode((string) file_get_contents(hippoFlashFile()), true); $x['disks']['MODEL_SERIAL-disk1'] = $f($x['disks']['MODEL_SERIAL-disk1']); file_put_contents(hippoFlashFile(), json_encode($x)); };
    $ini = function (HippoOpBench $o, array $disk, array $var = []): void { $o->ini = array_replace_recursive($o->ini, $disk); $o->var = $var + $o->var; $o->again(); };
    $blk = null;
    foreach (['/dev/loop0', '/dev/nbd0', '/dev/sda', '/dev/vda'] as $x) {
        $blk ??= @filetype($x) === 'block' ? $x : null;              // only its numbers are asked for, it is never opened
    }
    $cases = [
        'the array is started' => ['array', fn ($o) => $ini($o, [], ['fsState' => 'Started'])],
        'the array is starting' => ['array', fn ($o) => $ini($o, [], ['fsState' => 'Starting'])],
        'the array is stopping' => ['array', fn ($o) => $ini($o, [], ['fsState' => 'Stopping'])],
        'the array is formatting' => ['array', fn ($o) => $ini($o, [], ['fsState' => 'Formatting'])],
        'Unraid says nothing' => ['array', fn ($o) => file_put_contents("{$o->b->tmp}/lab/var.ini", '')],
        'Unraid\'s driver is on' => ['array', fn ($o) => $ini($o, [], ['mdState' => 'STARTED'])],
        'one of the array\'s own devices is there' => ['array', fn ($o) => mkdir("{$o->b->tmp}/lab/block/md1p1")],
        'another disk in its place' => ['none', fn ($o) => $ini($o, ['disk1' => ['id' => 'MODEL_OTHER', 'idSb' => 'MODEL_OTHER']]), 'MODEL_OTHER'],
        'another disk in its place, the page still showed the old one' => ['changed', fn ($o) => $ini($o, ['disk1' => ['id' => 'MODEL_OTHER', 'idSb' => 'MODEL_OTHER']])],
        'its name by serial leads to another disk' => ['unsure', function ($o) { unlink("{$o->b->tmp}/byid/ata-MODEL_SERIAL-disk1"); symlink('../../sdh', "{$o->b->tmp}/byid/ata-MODEL_SERIAL-disk1"); }],
        'two disks say the same serial' => ['unsure', fn ($o) => $ini($o, ['tank' => ['id' => 'MODEL_SERIAL-disk1']])],
        'another size' => ['size', fn ($o) => file_put_contents($sdc($o) . '/size', '1230000')],
        'another sector size' => ['size', fn ($o) => file_put_contents($sdc($o) . '/queue/logical_block_size', '4096')],
        'read errors' => ['errors', fn ($o) => $ini($o, ['disk1' => ['numErrors' => '3']])],
        'Unraid has disabled it' => ['errors', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_DSBL']])],
        'Unraid calls it wrong, and it isn\'t the disk that belongs there' => ['assigned', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_WRONG', 'idSb' => 'MODEL_ELSE']])],
        'Unraid calls it new in its place, and parity works: it would empty it' => ['new', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_NEW']])],
        'Unraid calls it new in its place (after «New Config»)' => ['assigned', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_NEW'], 'parity' => ['status' => 'DISK_NEW']])],
        'Unraid builds the disk that is there anew' => ['placed', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_DSBL_NEW']])],
        'the examination found more wrong with it than its table' => ['errors', function ($o) { $x = json_decode((string) file_get_contents(hippoFlashFile()), true); file_put_contents(hippoFlashFile(), json_encode(['ill' => ['MODEL_SERIAL-disk1']] + $x)); }],
        'a disk without a place says the same serial' => ['unsure', fn ($o) => file_put_contents("{$o->b->tmp}/lab/devs.ini", "[\"dev1\"]\nname=\"dev1\"\nid=\"MODEL_SERIAL-disk1\"\ndevice=\"sdz\"\nsectors=\"1000\"\nsector_size=\"512\"\n")],
        'examined by an older version: whether it ever ran isn\'t known' => ['early', function ($o) use ($ini, $record) { $ini($o, ['disk1' => ['fsStatus' => 'Stopped']]); $record($o, fn ($e) => array_diff_key($e, ['ran' => 1])); }],
        'examined by an older version: what stands beside its file system isn\'t known' => ['early', function ($o) use ($ini, $record) { $ini($o, ['disk1' => ['fsStatus' => 'Stopped']]); $record($o, fn ($e) => ['besides' => [[null, 'x', 0]]] + $e); }],
        'something without a uuid stands beside its file system' => ['beside', fn ($o) => $record($o, fn ($e) => ['besides' => [['', 'x', 0]]] + $e)],
        'the record knows no uuid' => ['way', fn ($o) => $record($o, fn ($e) => ['uuid' => ''] + $e)],
        'the record calls it by another name of /dev/disk/by-id' => ['unsure', fn ($o) => $record($o, fn ($e) => ['byid' => 'ata-MODEL_SERIAL-other'] + $e)],
        'a VM has it open for SCSI commands, not as a disk' => ['held_open', function ($o) use ($proc) { mkdir("{$o->b->tmp}/sys/dev/char/" . hippoOpNumbers((int) stat('/dev/null')['rdev']) . '/device/block/sdc', 0700, true); $proc($o, [7 => '/dev/null']); }],
        'smartctl gives no answer' => ['mute', fn ($o) => $o->b->say['sdc']['about'] = [1, '']],
        'smartctl answers, and not about a disk' => ['mute', fn ($o) => $o->b->say['sdc']['about'] = [0, '{"json_format_version":[1,0]}']],
        'never seen mounted here' => ['blind', fn ($o) => $record($o, fn ($e) => ['blind' => true] + $e)],
        'no table of it in the record' => ['none', fn ($o) => $record($o, fn ($e) => ['table' => null] + $e)],
        'the table in the record is broken' => ['way', fn ($o) => $record($o, function ($e) { $e['table']['head'] = base64_encode('no'); $e['table']['start'] = 'no'; $e['table']['keep'] = 'x'; return $e; })],
        'moved since the examination' => ['moved', fn ($o) => $record($o, fn ($e) => ['name' => 'disk7'] + $e)],
        'one of a pool of several' => ['pool', fn ($o) => $record($o, fn ($e) => ['mates' => 2] + $e)],
        'Unraid starts from it' => ['way', fn ($o) => $record($o, fn ($e) => ['boots' => true] + $e)],
        'mounted' => ['held_mount', fn ($o) => file_put_contents("{$o->b->tmp}/proc/self/mountinfo", "31 22 8:33 / /mnt/disks/x rw - xfs /dev/whatever rw\n")],
        'mounted, as btrfs says it (numbers of its own)' => ['held_mount', fn ($o) => file_put_contents("{$o->b->tmp}/proc/self/mountinfo", "31 22 0:51 / /mnt/disks/x rw - btrfs /dev/sdc1 rw\n")],
        'mounted in a container alone' => ['held_mount', fn ($o) => $proc($o, [], "31 22 8:33 / /data rw - xfs /dev/x rw\n")],
        'what is mounted can\'t be asked' => ['held_mount', fn ($o) => unlink("{$o->b->tmp}/proc/self/mountinfo")],
        'swap' => ['held_swap', fn ($o) => file_put_contents("{$o->b->tmp}/proc/swaps", "Filename Type\n/dev/sdc1 partition 1 0 -2\n")],
        'something is built on it' => ['held_over', fn ($o) => mkdir($sdc($o) . '/sdc1/holders/dm-0', 0700, true)],
        'btrfs has it' => ['held_btrfs', fn ($o) => mkdir("{$o->b->tmp}/sys/fs/btrfs/aaaa/devices/sdc1", 0700, true)],
        'an imported pool has it' => ['held_zfs', function ($o) { mkdir("{$o->b->tmp}/sys/module/zfs", 0700, true); file_put_contents("{$o->b->tmp}/op-zpool", "#!/bin/bash\n[ \"\$*\" = 'status -LP' ] && printf '  pool: x\\n\\t/dev/sdc1  ONLINE 0 0 0\\n'\n"); }],
        'ZFS doesn\'t answer' => ['held_zfs', function ($o) { mkdir("{$o->b->tmp}/sys/module/zfs", 0700, true); file_put_contents("{$o->b->tmp}/op-zpool", "#!/bin/bash\nexit 1\n"); }],
        'a loop device lies on it' => ['held_loop', fn ($o) => $file($o, 'sys/block/loop7/loop/backing_file', "/dev/sdc\n")],
        'handed to another machine' => ['held_target', fn ($o) => $file($o, 'sys/kernel/config/target/core/iblock_0/x/udev_path', "/dev/sdc\n")],
        'a VM or a program has it open' => ['held_open', fn ($o) => $proc($o, [0 => '/dev/pts/1', 7 => '/dev/sdc'])],
        'a program has its partition open' => ['held_open', fn ($o) => $proc($o, [7 => '/dev/sdc1'])],
        'a program has it open under another name' => $blk === null ? null : ['held_open', function ($o) use ($proc, $blk, $sdc) { file_put_contents($sdc($o) . '/dev', hippoOpNumbers((int) stat($blk)['rdev'])); $proc($o, [7 => $blk]); }],
        'a self-test runs on it' => ['test', fn ($o) => $o->b->say['sdc']['about'] = [0, (string) json_encode(['smartctl' => [], 'ata_smart_data' => ['self_test' => ['status' => ['value' => 249]]]])]],
        'it can\'t be read' => ['unread', fn ($o) => $o->b->say['sdc']['spot'] = [1, '']],
        'its end can\'t be read whole' => ['unread', fn ($o) => $o->b->say['sdc']['start'] = [0, 'short']],
        'formatted anew, with the same layout' => ['proof', fn ($o) => $o->b->write('sdc', 32768, substr(hippoWhyImage('xfs-v4')['start'], 0, 65536))],
        'formatted anew, as something else' => ['proof', function ($o) { $x = hippoWhyImage('zfs'); $o->b->write('sdc', 32768, str_repeat("\0", HIPPO_MIB)); $o->b->write('sdc', 32768, $x['start']); $o->b->write('sdc', 32768 + $x['size'] - strlen($x['end']), $x['end']); }],
        'its file system isn\'t where the table says' => ['proof', fn ($o) => $o->b->write('sdc', 32768, str_repeat("\0", HIPPO_MIB))],
        'a second file system stands at the very beginning of the disk' => ['block', fn ($o) => $o->b->write('sdc', 1024, hippoMade('ext4')[1])],
        'the stick is full' => ['room', fn ($o) => $GLOBALS['hippoPaths']['boot'] = "{$o->b->tmp}/nowhere"],
        'the backup isn\'t what stands on the disk' => ['save', fn ($o) => $o->instead['save'] = ['$DISK > $SAVE-start.img', '$DISK | tr "\\000" x > $SAVE-start.img']],
        'the backup can\'t be written' => ['save', fn ($o) => $o->instead['save'] = ['> $SAVE-start.img', '> /nowhere-$SAVE/x']],
        'the log can\'t be written' => ['log', function ($o) { mkdir("{$o->b->tmp}/flash/x"); $GLOBALS['hippoOpLog'] = "{$o->b->tmp}/flash/none/ops.json"; }],
        'the good table can\'t be laid out' => ['table', fn ($o) => $o->instead['table'] = ['| gunzip >', '| gzip >']],
    ];
    foreach (array_filter($cases) as $what => $case) {
        [$no, $do] = $case;
        $o = new HippoOpBench('hippo-op-no');
        try {
            $o->accident('sdc', 'zero', false);
            // what the page shows is what stands there: the refusal comes from the job's own look, not from an old page
            $seen = fn (): string => hash('sha256', file_get_contents($o->b->at['sdc'][0], false, null, 0, HIPPO_MIB) . file_get_contents($o->b->at['sdc'][0], false, null, filesize($o->b->at['sdc'][0]) - HIPPO_MIB));
            $do($o);
            $before = $o->sum();
            $said = $o->job('write', 'disk1', $case[2] ?? 'MODEL_SERIAL-disk1', $seen());
            same("hippo op no: $what", [$no, false, true], [$said['no'] ?? null, in_array('write', array_diff($o->kinds(), $no === 'block' ? ['write'] : []), true), $before === $o->sum()]);
            $shown = $o->shown('disk1');
            if (!in_array($no, ['changed', 'block', 'room', 'save', 'log', 'table'], true)) {
                same("hippo op no: $what: the page says it too, before any click", $no, $shown['cant'] ?? null);
            }
        } finally {
            $o->close();
        }
    }
    $o = new HippoOpBench('hippo-op-seen');
    try {
        $o->accident('sdc', 'zero');
        $before = $o->sum();
        same('hippo op no: what stands on the disk isn\'t what the page showed', ['changed', [], $before], [$o->job('write', 'disk1', 'MODEL_SERIAL-disk1', str_repeat('0', 64))['no'], $o->kinds(), $o->sum()]);
        same('hippo op no: a parity disk, never', ['parity', [], $before], [$o->job('write', 'parity', 'MODEL_SERIAL-parity', str_repeat('0', 64))['no'], $o->kinds(), $o->sum()]);
        same('hippo op no: … nor is it ever looked at', [[], ['disk1', 'tank']], [$o->shown('parity'), array_column(hippoOpState($GLOBALS['hippoPaths'])['disks'], 'name')]);
        foreach ([['write', 'disk1'], ['write'], ['undo'], ['undo', 'no-such'], ['format', 'disk1'], []] as $args) {
            same('hippo op no: words that make no order: ' . implode(' ', $args), ['unknown', []], [$o->job(...$args)['no'] ?? null, $o->kinds()]);
        }
        $exam = fopen(hippoExamLock(), 'ce');
        flock($exam, LOCK_EX);
        same('hippo op no: an examination of his still reads', ['busy', $before], [$o->job('look')['no'], $o->sum()]);
        fclose($exam);
        $mine = fopen(hippoOpDir() . '/lock', 'ce');
        flock($mine, LOCK_EX);
        same('hippo op no: another operation runs: the second one goes without a word', [1, true], [hippoOpJob(['look'], $GLOBALS['hippoPaths']), hippoOpRuns()]);
        fclose($mine);
        // an array disk that a foreign table made Unraid call wrong is the disk that belongs there
        $o->accident('sdc', 'foreign');
        $o->ini['disk1']['status'] = 'DISK_WRONG';
        $o->again();
        same('hippo op: the array refuses the disk because of the foreign table on it: that is the very case', [null, 'ok'], [$o->operate('disk1')['no'] ?? null, hippoOps()[0]['phase'] ?? null]);
    } finally {
        $o->close();
    }
}

/** What happens between the first check and the write: asked again right before it, and then nothing is written */
function testHippoOpLastLook(): void
{
    $late = [
        'the array starts' => ['array', function (HippoOpBench $o) { $o->var['fsState'] = 'Starting'; $o->again(); }],
        'the array\'s devices appear' => ['array', fn (HippoOpBench $o) => mkdir("{$o->b->tmp}/lab/block/md1p1")],
        'somebody mounts it' => ['held_mount', fn (HippoOpBench $o) => file_put_contents("{$o->b->tmp}/proc/self/mountinfo", "31 22 8:32 / /mnt/disks/x rw - xfs /dev/sdc rw\n")],
        'another table appears on it' => ['changed', fn (HippoOpBench $o) => $o->accident('sdc', 'foreign')],
        'it stops answering' => ['unread', fn (HippoOpBench $o) => $o->b->say['sdc']['spot'] = [1, '']],
        'another disk is at its place' => ['none', function (HippoOpBench $o) { $o->ini['disk1']['id'] = $o->ini['disk1']['idSb'] = 'MODEL_OTHER'; $o->again(); }],
        'the record is another one' => ['changed', function (HippoOpBench $o) { $x = json_decode((string) file_get_contents(hippoFlashFile()), true); $x['disks']['MODEL_SERIAL-disk1']['at'] = 5; file_put_contents(hippoFlashFile(), json_encode($x)); }],
        'read errors come up' => ['errors', function (HippoOpBench $o) { $o->ini['disk1']['numErrors'] = '1'; $o->again(); }],
    ];
    foreach ($late as $what => [$no, $do]) {
        $o = new HippoOpBench('hippo-op-late');
        try {
            $o->accident('sdc', 'zero');
            $sum = null;
            // … after the backup was taken: the last moment there is
            $GLOBALS['hippoOpShell'] = (function (callable $was) use ($o, $do, &$sum): callable {
                return function (string $block) use ($was, $o, $do, &$sum): string {
                    $out = $was($block);
                    if ($o->kind($block) === 'save') {
                        $do($o);
                        $sum = $o->sum();
                    }
                    return $out;
                };
            })($GLOBALS['hippoOpShell']);
            $said = $o->operate('disk1');
            same("hippo op late: between the backup and the write $what: nothing is written", [$no, ['table', 'save'], true, 'stop', $no], [$said['no'] ?? null, $o->kinds(), $sum === $o->sum(), hippoOps()[0]['phase'] ?? null, hippoOps()[0]['no'] ?? null]);
            same("hippo op late: … and there is nothing to take back: $what", ['undo_nothing', true], [$o->job('undo', hippoOps()[0]['op'])['no'], $sum === $o->sum()]);
        } finally {
            $o->close();
        }
    }
}

/**
 * Nobody in the office asks the array's driver by itself. With the array stopped Unraid loads it anew after every change of a disk, and one read of /proc/mdstat in that moment brings the kernel down: no array starts any more until the
 * server was restarted (seen after the third operation on a real one). Only the sheet's blocks for the running array name it, and they ask the array's device first, which isn't there with the array stopped
 */
function testHippoNoDriver(): void
{
    $found = [];
    foreach (['agent', 'src', 'plugin', 'public', 'backup', 'gather', 'smartmover', 'helper', 'mediacache', 'monitoring'] as $dir) {
        foreach (is_dir(OFFICE_DIR . "/$dir") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OFFICE_DIR . "/$dir", FilesystemIterator::SKIP_DOTS)) : [] as $f) {
            if (!$f->isFile() || !in_array($f->getExtension(), ['php', 'sh', 'page', 'plg', ''], true)) {
                continue;
            }
            $text = $f->getExtension() === 'php' ? php_strip_whitespace($f->getPathname()) : (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($f->getPathname()));
            $n = preg_match_all('/mdstat|mdcmd|md_mod|md-mod/', $text);
            $n > 0 && $found[$f->getFilename()] = $n;
        }
    }
    ksort($found);
    // paritywhy.php reads what the syslog and the cron files say of mdcmd
    same('hippo no driver: nobody reads /proc/mdstat or calls mdcmd', ['hippocrash-file.php' => 4, 'paritywhy.php' => 2], $found);
    $file = (string) file_get_contents(OFFICE_DIR . '/agent/desks/hippocrash-file.php');
    $code = '';
    foreach (['hippoSheetParity', 'hippoSheetPart'] as $name) {
        $code .= preg_match("/^function $name\\(.*?^}/ms", $file, $m) ? $m[0] : '';
    }
    same('hippo no driver: … in the sheet\'s blocks for the running array alone', 4, preg_match_all('/mdstat|mdcmd/', $code));
    $seen = 0;
    foreach (['gpt', 'mbr'] as $label) {
        $o = new HippoOpBench('hippo-no-driver', $label);
        try {
            foreach (hippoOpRecord() as $e) {
                foreach ([...hippoSheet($e), ...hippoSheetMarks($e), ...hippoSheetHead($e)] as [$k, $block]) {
                    $at = strpos($block, '/proc/mdstat');
                    $dev = strpos($block, 'blockdev --getsize64 $PART');
                    $seen += (int) ($at !== false);
                    in_array($k, ['table', 'save', 'write', 'look'], true) && same("hippo no driver: {$e['name']}, $label, $k: it isn't asked", [false, false], [$at, strpos($block, 'mdcmd')]);
                    $at !== false && check("hippo no driver: {$e['name']}, $label, $k: the array's own device first", $dev !== false && $dev < $at && (strpos($block, 'mdcmd') ?: PHP_INT_MAX) > $at);
                }
            }
            // … nor by what he runs himself, there and back
            $o->accident('sdc', 'foreign');
            $o->operate('disk1');
            $ran = $o->ran;
            $o->job('undo', hippoOps()[0]['op']);
            same("hippo no driver: $label: an operation and its way back", [['table', 'save', 'write', 'look', 'undo'], 0], [array_column([...$ran, ...$o->ran], 0), preg_match_all('/mdstat|mdcmd/', implode("\n", array_column([...$ran, ...$o->ran], 1)))]);
        } finally {
            $o->close();
        }
    }
    check('hippo no driver: a block for the running array was among them', $seen > 0);
}

/** The array starts while he works. Before the first byte: nothing is written, however late it begins. After that it is the start that waits, for as long as he holds his lock (event/starting) */
function testHippoOpStart(): void
{
    $start = ['Unraid begins to start it' => function (HippoOpBench $o): void { $o->var['fsState'] = 'Starting'; $o->again(); }, 'its devices are there' => fn (HippoOpBench $o) => mkdir("{$o->b->tmp}/lab/block/md1p1"),
              'Unraid\'s file is gone' => fn (HippoOpBench $o) => unlink("{$o->b->tmp}/lab/var.ini"), 'the kernel\'s list is gone' => fn (HippoOpBench $o) => rename("{$o->b->tmp}/lab/block", "{$o->b->tmp}/lab/block-away")];
    foreach ($start as $what => $do) {
        foreach (['write', 'undo'] as $kind) {
            $o = new HippoOpBench('hippo-op-start');
            try {
                $o->accident('sdc', 'zero');
                $o->job('look');
                $seen = (string) $o->shown('disk1')['look']['seen'];
                $kind === 'undo' && $o->job('write', 'disk1', 'MODEL_SERIAL-disk1', $seen);
                $sum = $o->sum();
                $o->before[$kind] = function (HippoOpBench $o) use ($do): void { $o->before = []; $do($o); };                // the block has begun, and has all its questions before it
                $kind === 'undo' ? $o->job('undo', hippoOps()[0]['op']) : $o->job('write', 'disk1', 'MODEL_SERIAL-disk1', $seen);
                same("hippo op start: $what after the $kind block has begun: nothing is written", [true, $kind], [$sum === $o->sum(), $o->kinds()[count($o->kinds()) - 1]]);
                is_dir("{$o->b->tmp}/lab/block-away") && rename("{$o->b->tmp}/lab/block-away", "{$o->b->tmp}/lab/block");
            } finally {
                $o->close();
            }
        }
    }
    $dir = sys_get_temp_dir() . '/office-tests-hippo-start-' . getmypid();
    mkdir($dir, 0700);
    try {
        $hook = function (string $lock): array { $t = hrtime(true); exec('bash ' . escapeshellarg(OFFICE_DIR . '/plugin/event/starting') . ' ' . escapeshellarg($lock) . ' 2>&1', $out, $exit); return [$exit, $out, (hrtime(true) - $t) / 1e9]; };
        check('hippo op start: the hook can be run', is_executable(OFFICE_DIR . '/plugin/event/starting'));
        [$exit, $out, $took] = $hook("$dir/lock");
        same('hippo op start: he never worked here: nobody waits', [0, [], true], [$exit, $out, $took < 1]);
        touch("$dir/lock");
        [$exit, $out, $took] = $hook("$dir/lock");
        same('hippo op start: he doesn\'t work right now: nobody waits', [0, [], true], [$exit, $out, $took < 1]);
        $p = proc_open(['flock', '-x', "$dir/lock", 'sh', '-c', 'echo on; sleep 1.5'], [1 => ['pipe', 'w']], $io);
        fgets($io[1]);
        [$exit, $out, $took] = $hook("$dir/lock");
        same('hippo op start: he works: the start waits until he has let go, and no longer', [0, [], true], [$exit, $out, $took > 1 && $took < 10]);
        proc_close($p);
        same('hippo op start: … a minute at most, whatever holds him up', 1, preg_match('/^\[\[.*flock -s -w 60 "\$lock" true$/m', (string) file_get_contents(OFFICE_DIR . '/plugin/event/starting')));
        same('hippo op start: it is his own lock', 1, substr_count((string) file_get_contents(OFFICE_DIR . '/plugin/event/starting'), '/var/run/unraid-secretary-office/hippocrash-op/lock'));
    } finally {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}

/** While he works, and from the click until a look has said how the disks are, nothing allows the array's start: not his page, not the notice, not a card. And how long the array has been starting or stopping */
function testHippoOpWaits(): void
{
    $o = new HippoOpBench('hippo-op-waits');
    try {
        $state = fn (): array => hippoOpState($GLOBALS['hippoPaths']);
        $may = fn (array $s): array => [$s['begin']['do'], array_values(array_unique(array_column(array_merge(...array_column($s['ops'], 'steps') ?: [[]]), 'do'))), $s['job'] !== null];
        $o->accident('sdc', 'zero');
        $o->operate('disk1');
        same('hippo op waits: operated, nobody works: he says start it', ['start', true, false], [$may($state())[0], in_array('start', $may($state())[1], true), $may($state())[2]]);
        $seen = [];
        foreach (['undo', 'write', 'look', 'save', 'table'] as $kind) {
            $o->before[$kind] = function () use (&$seen, $kind, $state, $may): void { $lock = fopen(hippoOpDir() . '/lock', 'ce'); $seen[$kind] = [$may($state())[0], in_array('start', $may($state())[1], true)]; fclose($lock); };
        }
        $o->job('undo', hippoOps()[0]['op']);
        $o->operate('disk1');
        $o->before = [];
        ksort($seen);
        same('hippo op waits: at every step of an operation and of its way back', array_fill_keys(['look', 'save', 'table', 'undo', 'write'], ['wait', false]), $seen);
        $begun = [];
        $go = function () use (&$begun, $state, $may): void { $begun = [$may($state()), hippoOpKept('ask')]; };
        hippoOpKeep('ask', ['v' => 1, 'at' => time(), 'do' => 'undo', 'op' => hippoOps()[0]['op']]);
        hippoOpNight(1, $go);
        same('hippo op waits: taken by the night shift, and his job has no lock yet', [['wait', [], true], [], 'wait'], [$begun[0] ?? null, $begun[1] ?? null, hippoOpKept('state')['begin']['do']]);
        hippoOpKeep('step', ['do' => 'undo', 'step' => 'write', 'name' => 'disk1', 'at' => time() - 60]);
        same('hippo op waits: his job is gone and never said how it ended: he looks first', ['look', false], [$may($state())[0], in_array('start', $may($state())[1], true)]);
        $o->job('look');
        same('hippo op waits: … and that look settles it', 'start', $may($state())[0]);

        // the page's side: between the click and the next state
        $run = dirname(hippoOpDir()) . '/web-waits';
        mkdir("$run/hippocrash-op", 0700, true);
        file_put_contents("$run/web.php", '<?php require ' . var_export(OFFICE_DIR . '/src/bootstrap.php', true) . '; require_once ' . var_export(OFFICE_DIR . '/src/hippocrash-stopped.php', true) . '; $run = ' . var_export($run, true) . ';' . <<<'PHP'
            $agent = ['running' => false, 'no_data' => ['array' => 'Stopped', 'dir' => '/x']];
            $put = function (string $what, ?array $x) use ($run): void { $x === null ? @unlink("$run/hippocrash-op/$what.json") : file_put_contents("$run/hippocrash-op/$what.json", json_encode($x)); };
            $now = time();
            $see = function () use ($agent, $run): array { $s = officeHippoStopped($agent, $run); return [$s['begin']['do'], $s['job']['do'] ?? null, officeHippoStoppedNotice($s), officeHippoStoppedAsk('hippocrash.op_look', [], $agent, $run, 0.0)['error']['key'] ?? null]; };
            $put('state', ['time' => $now, 'disks' => [], 'job' => null, 'begin' => ['do' => 'start', 'pools' => [], 'none' => []]]);
            $out['idle'] = array_slice([officeHippoStopped($agent, $run)['begin']['do'], officeHippoStoppedNotice(officeHippoStopped($agent, $run))], 0);
            $put('ask', ['v' => 1, 'at' => $now, 'do' => 'undo', 'op' => 'x']);
            $out['asked'] = $see();
            $put('step', ['do' => 'write', 'step' => 'begin', 'name' => 'disk1', 'at' => $now]);
            $put('ask', null);
            $out['taken'] = $see();
            $put('step', ['do' => 'write', 'step' => 'write', 'name' => 'disk1', 'at' => $now - 20]);
            $out['left'] = officeHippoStopped($agent, $run)['begin']['do'];
            $put('step', null);
            $put('ask', ['v' => 1, 'at' => $now - 600, 'do' => 'undo']);
            $out['old'] = officeHippoStopped($agent, $run)['begin']['do'];
            echo json_encode($out);
            PHP);
        $web = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$run/web.php")), true) ?? [];
        same('hippo op waits: the page before a click', ['start', null], $web['idle'] ?? null);
        same('hippo op waits: … from the click on, though the state is from before', [['wait', 'undo', 'works', 'op_busy'], ['wait', 'write', 'works', 'op_busy']], [$web['asked'] ?? null, $web['taken'] ?? null]);
        same('hippo op waits: … what an older job or an older click left says nothing: the newer state does', ['start', 'start'], [$web['left'] ?? null, $web['old'] ?? null]);

        // the array starts, or stops, and doesn't come to an end
        $tick = function (string $word, ?int $ago = null) use ($o, $go): array { $o->var['fsState'] = $word; $o->again(); $ago !== null && hippoOpKeep('moves', ['at' => time() - $ago] + hippoOpKept('moves')); $GLOBALS['hippoOpNext'] = -INF; hippoOpNight(1, $go); $s = hippoOpKept('state'); return [$s['stopped'], $s['long'], $s['begin']['do']]; };
        same('hippo op waits: the array starts · for four minutes · for more than five · then it stops, from the beginning · and is stopped', [[false, false, 'wait'], [false, false, 'wait'], [false, true, 'wait'], [false, false, 'wait'], [true, false, 'start'], []],
            [$tick('Starting'), $tick('Starting', 240), $tick('Starting', 301), $tick('Stopping'), $tick('Stopped'), hippoOpKept('moves')]);
        $o->accident('sdc', 'zero');
        $o->job('look');
        $o->before['write'] = function (HippoOpBench $o): void { $o->before = []; throw new RuntimeException('killed'); };
        $o->job('write', 'disk1', 'MODEL_SERIAL-disk1', (string) $o->shown('disk1')['look']['seen']);
        $tick('Starting');
        same('hippo op waits: an operation was broken off: what that one asks for is said, and no more', [false, false, 'look'], $tick('Starting', 400));
    } finally {
        $o->close();
    }
}

/** Broken off in the middle: what then stands there, that it can be done again, and that what was there first is never lost */
function testHippoOpBroken(): void
{
    $o = new HippoOpBench('hippo-op-broken', 'gpt');
    try {
        $whole = $o->sum();
        $o->accident('sdh', 'zero');
        $ill = $o->sum();
        // the end can't be written: half a table
        $end = 'dd if=$GOOD-end of=$DISK';
        $o->instead['write'] = [$end, 'false if=$GOOD-end of=$DISK'];
        $said = $o->operate('tank');
        $first = hippoOps()[0];
        same('hippo op broken: the front stands, the end failed: he says so, and that it can be taken back', ['half', 'half', null], [$said['no'], $first['phase'], hippoOpState($GLOBALS['hippoPaths'])['ops'][0]['undo']]);
        same('hippo op broken: … taken back: the whole disk is what it was before he came', [null, $ill], [$o->job('undo', $first['op'])['no'] ?? null, $o->sum()]);

        // the process is gone in the middle (killed, the power): nothing is written down any more
        $o->instead = [];
        $o->before['write'] = function (HippoOpBench $o): void { $o->before = []; $o->b->write('sdh', 0, hippoTableRaw(hippoOpRecord()['MODEL_SERIAL-tank']['table'], (int) filesize($o->b->at['sdh'][0]))[0]); throw new RuntimeException('killed'); };
        $said = $o->operate('tank');
        $pub = hippoOpState($GLOBALS['hippoPaths'])['ops'][0];
        same('hippo op broken: killed after the front: the log knows that it had begun, and the page says «broken off»', ['failed', 'writing', true, 'nothing'], [$said['no'], $pub['phase'], $pub['broken'], $pub['undo']]);
        $o->job('look');
        same('hippo op broken: … looked at again: only the end is missing, and nothing speaks against going on', ['end', null, null], [$o->shown('tank')['look']['state'], $o->shown('tank')['look']['no'], $o->shown('tank')['cant']]);
        $mine = glob("{$o->room}/boot/*");
        $sums = array_map('md5_file', $mine);
        $said = $o->operate('tank');
        $op = hippoOps()[0];
        same('hippo op broken: … done again: the disk is whole, and every backup from before is still there as it was', [null, 'ok', $whole, $sums], [$said['no'] ?? null, $op['phase'], $o->sum(), array_map('md5_file', $mine)]);
        check('hippo op broken: … the page names both backups', count(array_unique(hippoOpState($GLOBALS['hippoPaths'])['ops'][0]['files'])) === 4);
        same('hippo op broken: … taken back: what stood there before he ever began, not the half in between', [null, $ill], [$o->job('undo', $op['op'])['no'] ?? null, $o->sum()]);

        // the same, and the entry never reached the flash, as its backup did: he knows nothing of that operation, claims nothing of it, and names the backup for as long as it lies there
        $log = (string) file_get_contents(hippoOpLog());
        $o->before['write'] = function (HippoOpBench $o): void { $o->before = []; $o->b->write('sdh', 0, hippoTableRaw(hippoOpRecord()['MODEL_SERIAL-tank']['table'], (int) filesize($o->b->at['sdh'][0]))[0]); throw new RuntimeException('killed'); };
        $o->operate('tank');
        ['op' => $op, 'saves' => $lost] = hippoOps()[0];
        file_put_contents(hippoOpLog(), $log);
        $half = $o->sum();
        $o->job('look');
        $s = hippoOpState($GLOBALS['hippoPaths']);
        same('hippo op broken: the entry is lost, half a table stands there: the page says what it sees, nothing of an operation, and names the backup', ['end', null, false, [$lost['start']['file']], [$lost['start']['file']]],
            [$o->shown('tank')['look']['state'], $o->shown('tank')['look']['no'], in_array($op, array_column($s['ops'], 'op'), true), $s['saves'], hippoOpPage($GLOBALS['hippoPaths'], [])['saves']]);
        $said = $o->operate('tank');
        same('hippo op broken: … done again: whole, and the first backup lies there as it was and is still named', [null, $whole, [$lost['start']['file']], array_column($lost, 'md5')],
            [$said['no'] ?? null, $o->sum(), hippoOpState($GLOBALS['hippoPaths'])['saves'], array_map(fn (array $f): string => (string) md5_file("{$o->room}/boot/{$f['file']}"), array_values($lost))]);
        same('hippo op broken: … taken back: what stood there right before, as he says, and that was the half', [null, $half], [$o->job('undo', hippoOps()[0]['op'])['no'] ?? null, $o->sum()]);
        $o->accident('sdh', 'zero');

        // the same, but between the two somebody else wrote to the disk: then what was there first is no way back any more
        $o->before['write'] = function (HippoOpBench $o): void { $o->before = []; throw new RuntimeException('killed'); };
        $o->operate('tank');
        $o->accident('sdh', 'foreign');
        $now = $o->sum();
        same('hippo op broken: a foreign table came between: the way back leads to that one', [null, null, $now], [$o->operate('tank')['no'] ?? null, $o->job('undo', hippoOps()[0]['op'])['no'] ?? null, $o->sum()]);

        // the kernel doesn't take the new table
        $o->told = 1;
        same('hippo op broken: the kernel keeps the old partitions: «restart once», and it is written all the same', [null, 'reboot', true], [$o->operate('tank')['no'] ?? null, hippoOps()[0]['phase'], $o->shown('tank')['look']['old']]);
        $o->told = 0;
        // … or only in a moment: udev still has the disk open
        $o->job('undo', hippoOps()[0]['op']);
        $n = 0;
        $tell = $GLOBALS['hippoOpTell'];
        $GLOBALS['hippoOpTell'] = function (string $dev) use (&$n, $tell): int { return ++$n < 3 ? 1 : $tell($dev); };
        same('hippo op broken: the kernel says no twice, then takes it: no restart is asked for', [null, 'ok', 3], [$o->operate('tank')['no'] ?? null, hippoOps()[0]['phase'], $n]);
        // … or it says yes and keeps the old ones all the same: what it has counts, not what it says
        $o->job('undo', hippoOps()[0]['op']);
        $GLOBALS['hippoOpTell'] = fn (string $dev): int => 0;
        same('hippo op broken: the kernel says yes and keeps the old partitions: «restart once»', [null, 'reboot'], [$o->operate('tank')['no'] ?? null, hippoOps()[0]['phase']]);
        $GLOBALS['hippoOpTell'] = $tell;
        // an operation with another one after it is no way back, even if the disk and every count looked as it left them
        $last = hippoOps()[0];
        $var = readCfg((string) $GLOBALS['hippoPaths']['var_ini']);
        $k = hippoKernel('sdh', (string) $GLOBALS['hippoPaths']['block']);
        function_exists('pcntl_signal') && same('hippo op broken: the job listens to a stop again once it is done', [SIG_DFL, SIG_DFL, SIG_DFL], array_map('pcntl_signal_get_handler', [SIGTERM, SIGINT, SIGHUP]));
        same('hippo op broken: only the last operation on a disk can be taken back', [null, 'later', null], [hippoOpFast($last, [$last], $var, $k, $GLOBALS['hippoPaths']),
            hippoOpFast($last, [['op' => 'newer'] + $last, $last], $var, $k, $GLOBALS['hippoPaths']), hippoOpFast($last, [['op' => 'newer', 'id' => 'ANOTHER'] + $last, $last], $var, $k, $GLOBALS['hippoPaths'])]);

        // two within one second: the second one's backup would have the first one's name
        $o->job('undo', hippoOps()[0]['op']);
        unlink("{$o->b->tmp}/cmds/date");
        file_put_contents("{$o->b->tmp}/cmds/date", "#!/bin/bash\necho 20270101-120000\n");
        chmod("{$o->b->tmp}/cmds/date", 0700);
        $one = $o->operate('tank')['no'] ?? null;
        $file = glob("{$o->room}/boot/*20270101-120000-start.img")[0];
        $md5 = md5_file($file);
        $o->job('undo', hippoOps()[0]['op']);
        $o->b->write('sdh', 0, str_repeat('X', 512));
        $o->b->write('sdh', (int) filesize($o->b->at['sdh'][0]) - 512, str_repeat('X', 512));
        $sum = $o->sum();
        same('hippo op broken: a backup is never written over: no name for it, no operation', [null, 'save', $md5, $sum], [$one, $o->operate('tank')['no'] ?? null, md5_file($file), $o->sum()]);
    } finally {
        $o->close();
    }
}

/** Somebody made the partition and its file system bigger and nobody examined the disk since: the record's table would cut it short. The operation says no, and so does the sheet's block for itself — also with any line of it lost */
function testHippoOpGrown(): void
{
    $o = new HippoOpBench('hippo-op-grown');
    try {
        // the real thing, on both disks: as long as its partition goes, one block longer doesn't
        foreach (['disk1' => ['sdc', 32768, 'xfs'], 'tank' => ['sdh', HIPPO_MIB, 'zfs']] as $name => [$dev, $from, $fs]) {
            $o->accident($dev, 'zero');
            $file = $o->b->at[$dev][0];
            $len = hippoWhyImage($fs)['size'];
            $read = fn (int $at, int $n): string => (string) file_get_contents($file, false, null, $from + $at, $n);
            $was = $fs === 'xfs' ? [0 => $read(0, 4096)] : array_combine($at = [0, 262144, $len - 524288, $len - 262144], array_map(fn (int $a): string => $read($a, 262144), $at));
            $long = function (int $bytes) use ($o, $dev, $from, $fs, $was): void {
                foreach ($was as $at => $b) {
                    $o->b->write($dev, $from + $at, $fs === 'xfs' ? hippoLong('xfs', $b, $bytes) : hippoLongLabel($b, $at, $bytes));
                }
            };
            $long($len);
            same("hippo op grown: $fs, exactly as long as its partition: operated, and taken back", [null, null], [$o->operate($name)['no'] ?? null, $o->job('undo', hippoOps()[0]['op'])['no'] ?? null]);
            $long($len + 4096);
            $sum = $o->sum();
            $n = count(hippoOps());
            $said = $o->operate($name);
            same("hippo op grown: $fs, one block longer: no, and no block runs", ['long', [], $n, $sum], [$said['no'] ?? null, $o->kinds(), count(hippoOps()), $o->sum()]);
            same("hippo op grown: $fs: the page says it before any click", ['gone', 'long'], [$o->shown($name)['look']['state'], $o->shown($name)['look']['no']]);
            foreach ($was as $at => $b) {
                $o->b->write($dev, $from + $at, $b);
            }
        }

        // the sheet's block alone: every kind of file system, and every line of the question lost
        $e = hippoOpRecord()['MODEL_SERIAL-disk1'];
        $len = hippoWhyImage('xfs')['size'];
        [$from, $sectors, $size] = [32768, intdiv($len, 512), (int) $e['size']];
        $run = fn (string $block): string => $GLOBALS['hippoOpShell']($block);
        $zero = str_repeat("\0", HIPPO_MIB);
        foreach (['xfs', 'btrfs', 'ext4', 'zfs', 'luks2'] as $fs) {
            [$at, $sb, , , $uuid] = hippoMade($fs);
            $entry = ['uuid' => $uuid, 'fs' => $fs === 'luks2' ? 'xfs' : $fs, 'luks' => $fs === 'luks2'] + $e;
            $blocks = array_column(hippoSheet($entry), 1, 0);
            $set = function (int $bytes) use ($o, $fs, $at, $sb, $from, $len, $zero): void {
                $o->b->write('sdc', 0, $zero);
                $o->b->write('sdc', $from, $zero);
                $o->b->write('sdc', $from + $len - HIPPO_MIB, $zero);
                $o->b->write('sdc', $from + $at, match ($fs) {
                    'zfs' => preg_replace_callback('/(asize\0\0\0.{8}).{8}/s', fn (array $m): string => $m[1] . pack('J', $bytes - 4718592), $sb),
                    'luks2' => $sb,
                    default => hippoLong($fs, $sb, $bytes),
                });
                array_map(fn (array $m) => $o->b->write('sdc', $from + $m[0], $m[1]), hippoFarSign($fs, $sb, $len));
                $fs === 'luks2' && $o->b->write('sdc', 0, substr(hippoMakeMbr(64, intdiv($bytes, 512), 'grew')[0], 0, 512));
            };
            $try = function (string $block) use ($o, $run, $blocks): array {
                $run($blocks['table']);
                $sum = $o->sum();
                $says = explode("\n", rtrim($run($block)));
                return [end($says), $sum === $o->sum()];
            };
            $set($len);
            same("hippo sheet grown: $fs, as long as the record's partition: the table goes back", ['OK', false], $try($blocks['write']));
            $set($len + 4096);
            same("hippo sheet grown: $fs, longer: STOP, and nothing is written", ['STOP', true], $try($blocks['write']));
            $fits = array_filter(explode("\n", hippoSheetFits($entry, "64:$sectors")), fn (string $l): bool => $l !== '');
            $odd = [];
            foreach ($fits as $i => $line) {
                $less = str_replace(implode("\n", $fits), implode("\n", array_diff_key($fits, [$i => 1])), $blocks['write'], $one);
                [$says, $same] = $try($less);
                $one === 1 && $same && $says !== 'OK' || $odd[] = trim($line) . " $says";
            }
            same("hippo sheet grown: $fs, longer, and one line of the question lost: never written", [true, []], [count($fits) > 3, $odd]);
            if ($fs === 'luks2') {
                $set($size + 512000);
                same('hippo sheet grown: an encrypted one, today\'s partition reaches past the disk\'s end: nobody made that here', ['OK', false], $try($blocks['write']));
            } else {
                $set($len + 4096);
                $o->b->write('sdc', $from + $at, str_repeat("\0", 65536));
                same("hippo sheet grown: $fs, its mark is gone too: nothing says how long it is, the table goes back first", ['OK', false], $try($blocks['write']));
            }
        }
        // how long it is can't be asked: no
        [$at, $sb, , , $uuid] = hippoMade('xfs');
        $o->b->write('sdc', $from, hippoLong('xfs', $sb, $len));
        $block = array_column(hippoSheet(['uuid' => $uuid] + $e), 1, 0);
        $run($block['table']);
        $sum = $o->sum();
        $o->instead['write'] = ['-s FSLASTBLOCK', '-s FSNOSUCH'];
        same('hippo sheet grown: an older blkid that doesn\'t say how long it is: STOP', [true, $sum], [str_ends_with(rtrim($run($block['write'])), 'STOP'), $o->sum()]);
    } finally {
        $o->close();
    }
}

/**
 * A partition editor moved the partition with everything in it: at the old place the shell of the file system still stands, whole to look at, and the record's table would lead there — the files would be gone, and what is written then
 * breaks them for good. Neither he nor the sheet writes, whatever tells of the new place: today's table, or the kernel alone
 */
function testHippoOpMoved(): void
{
    foreach (['mbr', 'gpt'] as $label) {
        $o = new HippoOpBench("hippo-op-moved-$label", $label);
        try {
            foreach (['disk1' => ['sdc', 64, 'xfs'], 'tank' => ['sdh', 2048, 'zfs']] as $name => [$dev, $first, $fs]) {
                $at = "hippo op moved: $label, $fs";
                $x = hippoWhyImage($fs);
                $size = (int) filesize($o->b->at[$dev][0]);
                $last = $first + 1024 + intdiv($x['size'], 512) - 1;
                $table = fn (int $from): array => $label === 'mbr' ? hippoMakeMbr($from, $last - $from + 1, 'tool') : hippoMakeGpt([[$from, $last]], $size, 512, 'tool');
                $lay = function (array $ends) use ($o, $dev, $size): void { $o->b->write($dev, 0, substr($ends[0], 0, 17408)); $o->b->write($dev, $size - 33 * 512, substr($ends[1], -33 * 512)); };
                $o->b->write($dev, ($first + 1024) * 512, $x['start']);
                $o->b->write($dev, ($first + 1024) * 512 + $x['size'] - strlen($x['end']), $x['end']);
                $lay($table($first + 1024));
                $o->kernel($dev);
                $sum = $o->sum();
                $said = $o->operate($name);
                $row = $o->shown($name);
                same("$at: that is the user's own table: nothing is written, and nothing is to be done", ['mine', [], 'alike', null, $sum], [$said['no'] ?? null, $o->kinds(), $row['state'], $row['todo'], $o->sum()]);
                $blocks = array_column(hippoSheet(hippoOpRecord()["MODEL_SERIAL-$name"]), 1, 0);
                $try = function (string $block) use ($o, $blocks): string { $GLOBALS['hippoOpShell']($blocks['table']); $says = explode("\n", rtrim($GLOBALS['hippoOpShell']($block))); return end($says); };
                same("$at: the sheet stops too", ['STOP', $sum], [$try($blocks['write']), $o->sum()]);
                // Unraid doesn't take it with that table: all the same
                $name === 'disk1' && $o->ini['disk1']['status'] = 'DISK_WRONG';
                $o->again();
                same("$at: … nor when Unraid calls it the wrong disk", [$name === 'disk1' ? 'long' : 'mine', [], $sum], [$o->operate($name)['no'] ?? null, $o->kinds(), $o->sum()]);
                unset($o->ini['disk1']['status']);
                $o->ini['disk1']['status'] = 'DISK_OK';
                $o->again();
                // … and when the kernel was never told of that table: then the disk alone says where the file system went
                $good = hippoOpRecord()["MODEL_SERIAL-$name"];
                $kernel = ['dev' => $dev, 'size' => $size, 'sector' => 512, 'parts' => [1 => ['dev' => "{$dev}1", 'start' => $first * 512, 'size' => $good['table']['parts'][0][2]]]];
                [$front, $end] = [(string) file_get_contents($o->b->at[$dev][0], false, null, 0, HIPPO_MIB), (string) file_get_contents($o->b->at[$dev][0], false, null, $size - HIPPO_MIB)];
                $now = hippoTable($front, $end, $size, 512);
                same("$at: … moved, by today's table alone", [true, 'same'], array_values(array_intersect_key((array) hippoProof($good, $kernel, $now), ['moved' => 1, 'leads' => 1])));
                $label === 'gpt' && same("$at: … moved, by its second copy alone", true, hippoProof($good, $kernel, null, hippoGpt($end, $size - HIPPO_MIB, $size - 512, 512))['moved'] ?? null);
                // then that table went too: the kernel still knows where it led
                $o->accident($dev, 'zero', false);
                $sum = $o->sum();
                same("$at: its table is gone as well, and only the kernel still knows: no", ['long', [], 'gone', 'forum', $sum], [$o->operate($name)['no'] ?? null, $o->kinds(), ($row = $o->shown($name))['state'], $row['todo'], $o->sum()]);
                // a foreign table beginning at that place, and nothing of the file system there: the accident it is. (It ends where the good one does: a ZFS's last two labels lie in it)
                $o->b->write($dev, ($first + 1024) * 512, str_repeat("\0", strlen($x['start'])));
                $last -= 1024;
                $o->b->write($dev, $first * 512, $x['start']);
                $o->b->write($dev, ($last + 1) * 512 - strlen($x['end']), $x['end']);
                $lay($table($first + 1024));
                $o->kernel($dev);
                same("$at: another table at that place, and nothing of it there: written back", null, $o->operate($name)['no'] ?? null);
                // moved, and no table anywhere tells of it any more, nor the kernel: the beginning it left is whole, and what stands farther in is shifted: its second sign isn't where it belongs
                $shift = function () use ($o, $dev, $first, $fs, $x): void {
                    foreach ($fs === 'xfs' ? $x['more'] : [[intdiv($x['size'], 262144) * 262144 - 524288, str_repeat("\0", 262144)]] as [$far, $bytes]) { $o->b->write($dev, $first * 512 + $far, str_repeat("\0", strlen($bytes))); }
                };
                $o->again();
                $o->accident($dev, 'zero');
                $shift();
                $sum = $o->sum();
                same("$at: no table left, and the kernel doesn't know either: no", ['torn', [], 'gone', 'forum', $sum], [$o->operate($name)['no'] ?? null, $o->kinds(), ($row = $o->shown($name))['state'], $row['todo'], $o->sum()]);
                same("$at: … nor does the sheet write", ['STOP', $sum], [$try($blocks['write']), $o->sum()]);
                $entry = hippoOpRecord()["MODEL_SERIAL-$name"];
                $fits = array_filter(explode("\n", hippoSheetFits($entry, $first . ':' . intdiv($x['size'], 512))), fn (string $l): bool => $l !== '');
                $odd = [];
                foreach ($fits as $line) {
                    $without = substr_replace($blocks['write'], '', (int) strpos($blocks['write'], "$line\n"), strlen($line) + 1);
                    $says = $without === $blocks['write'] ? 'not in it' : $try($without);
                    $says !== 'OK' && $says !== 'not in it' && $o->sum() === $sum || $odd[] = trim($line) . " $says";
                }
                same("$at: … with a line of that question lost neither", [true, []], [count($fits) > 5, $odd]);
                if ($fs === 'xfs') {                    // the sheet could bring its mark back, onto the same shell
                    $o->b->write($dev, $first * 512, str_repeat("\0", 4));
                    $whole = $sum;
                    $sum = $o->sum();
                    same("$at: … its mark gone as well: no, and nobody is sent to the sheet for it", ['torn', $sum], [$o->operate($name)['no'] ?? null, $o->sum()]);
                    $o->b->write($dev, $first * 512, 'XFSB');
                    same("$at: … (the mark is back)", $whole, $o->sum());
                }
            }
        } finally {
            $o->close();
        }
    }

    // which second sign is asked for, and where
    $uuid = bin2hex(random_bytes(16));
    $asked = [];
    $at = function (?int $place) use ($uuid, &$asked): callable { return function (int $at, int $n) use ($place, $uuid, &$asked): string { $asked[] = $at; return str_pad($at === $place ? str_repeat("\0", 32) . hex2bin($uuid) : '', $n, "\0"); }; };
    $long = ['xfs' => ['second' => 50 * HIPPO_MIB], 'btrfs' => ['bytes' => 200 * HIPPO_MIB], 'zfs' => [0 => ['pool' => $uuid], 2 => ['pool' => $uuid], 3 => ['pool' => $uuid]]];
    $second = fn (array $s, string $fs, ?int $place): bool => hippoSecond($s, $fs, $uuid, 300 * HIPPO_MIB, $at($place));
    same('hippo second: XFS and btrfs: there, and not there', [[true, false], [true, false]], [[$second($long, 'xfs', 50 * HIPPO_MIB), $second($long, 'xfs', null)], [$second($long, 'btrfs', 64 * HIPPO_MIB), $second($long, 'btrfs', null)]]);
    same('hippo second: … asked at these places alone', [50 * HIPPO_MIB, 64 * HIPPO_MIB], array_values(array_unique($asked)));
    $asked = [];
    same('hippo second: ZFS: the third label; the fourth alone may be the third, moved by one label', [true, false], [$second($long, 'zfs', null), $second(['zfs' => [0 => ['pool' => $uuid], 3 => ['pool' => $uuid]]], 'zfs', null)]);
    same('hippo second: a btrfs that ends before its copy, LUKS, ext: none to ask for', [true, true, true, []], [$second(['btrfs' => ['bytes' => 60 * HIPPO_MIB]], 'btrfs', null), $second([], 'luks', null), $second([], 'ext4', null), $asked]);
    same('hippo second: an XFS whose second allocation group isn\'t in the partition', false, $second(['xfs' => ['second' => 400 * HIPPO_MIB]], 'xfs', 400 * HIPPO_MIB));

    // the sheet's block alone: every kind of file system, and each line of the question lost
    $o = new HippoOpBench('hippo-op-moved-sheet');
    try {
        $e = hippoOpRecord()['MODEL_SERIAL-disk1'];
        $len = hippoWhyImage('xfs')['size'];
        // LUKS says nowhere how long it is: a longer partition at the same place tells that it grew, and one of the three may be the only one that knows (the kernel wasn't told · the table is gone)
        [$at, $sb, , , $uuid] = hippoMade('luks2');
        $n = (int) ($e['part'] ?? 1);
        [, $from, $size] = array_column($e['table']['parts'], null, 0)[$n];
        $luks = ['uuid' => $uuid, 'luks' => true] + $e;
        $o->b->write('sdc', $from + $at, $sb);
        $tab = fn (int $len): array => ['key' => "t$len", 'label' => 'mbr', 'parts' => [[$n, $from, $len]], 'tail' => null];
        foreach (['the table alone' => [$size + HIPPO_MIB, 0, $size], 'the second copy alone' => [0, $size + HIPPO_MIB, $size], 'the kernel alone' => [0, 0, $size + HIPPO_MIB], 'none, for it did not' => [$size, 0, $size]] as $who => [$t, $spare, $kernel]) {
            $p = hippoProof($luks, ['dev' => 'sdc', 'size' => (int) $e['size'], 'sector' => 512, 'parts' => [$n => ['dev' => "sdc$n", 'start' => $from, 'size' => $kernel]]], $t ? $tab($t) : null, $spare ? ['head' => 'x'] + $tab($spare) : null);
            same("hippo op moved: an encrypted one grew, and it knows: $who", ['whole', $who === 'none, for it did not'], [$p['own'] ?? null, $p['fits'] ?? null]);
        }
        // an ext4 he can't judge: nobody claims anything of it, and the sheet is the way
        [$at, $sb, , , $uuid] = hippoMade('ext4');
        $o->b->write('sdc', $from, str_repeat("\0", 65536));
        $o->b->write('sdc', $from + $at, $sb);
        $ext = ['uuid' => $uuid, 'fs' => 'ext4', 'luks' => false] + $e;
        $p = hippoProof($ext, ['dev' => 'sdc', 'size' => (int) $e['size'], 'sector' => 512, 'parts' => []], null);
        same('hippo op moved: an ext4: neither whole nor gone, so not he, but the sheet', [null, 'sheet'], [$p['own'] ?? null, hippoWay('gone', hippoProofNo((array) $p), true, false)]);
        foreach (['xfs', 'btrfs', 'ext4', 'zfs', 'luks2'] as $fs) {
            [$at, $sb, , , $uuid] = hippoMade($fs);
            $blocks = array_column(hippoSheet(['uuid' => $uuid, 'fs' => $fs === 'luks2' ? 'xfs' : $fs, 'luks' => $fs === 'luks2'] + $e), 1, 0);
            $set = function (int ...$places) use ($o, $at, $sb): void {
                $o->b->write('sdc', 0, str_repeat("\0", 3 * HIPPO_MIB));
                array_map(fn (int $x) => $o->b->write('sdc', $x + $at, $sb), $places);
                $o->b->write('sdc', 0, substr(hippoMakeMbr(2048, 400000, 'tool')[0], 0, 512));
            };
            $try = function (string $block) use ($o, $blocks): array {
                $GLOBALS['hippoOpShell']($blocks['table']);
                $sum = $o->sum();
                $says = explode("\n", rtrim($GLOBALS['hippoOpShell']($block)));
                return [end($says), $sum === $o->sum()];
            };
            $ask = array_values(array_filter(explode("\n", hippoSheetMoved($uuid, '64:' . intdiv($len, 512)))));
            $less = fn (array $gone): string => str_replace(implode("\n", $ask) . "\n", implode('', array_map(fn (string $l): string => "$l\n", array_diff_key($ask, $gone))), $blocks['write']);
            $fs === 'zfs' || $set(32768);           // (a made-up ZFS says it is longer than this partition)
            $fs === 'zfs' || same("hippo sheet moved: $fs, another table and nothing at its place: the table goes back", ['OK', false], $try($blocks['write']));
            $set(HIPPO_MIB);
            $alone = $try($less($ask));
            same("hippo sheet moved: $fs begins where today's partition does: STOP, and nothing is written; without the question it would be", [['STOP', true], ['OK', false]], [(function () use ($set, $try, $blocks): array { $set(HIPPO_MIB); return $try($blocks['write']); })(), $alone]);
            $odd = [];
            foreach ($ask as $i => $line) {
                $set(HIPPO_MIB);
                [$says, $same] = $try($less([$i => 1]));
                $same && $says !== 'OK' || $odd[] = trim($line) . " $says";
            }
            same("hippo sheet moved: $fs, one line of the question lost: never written", [5, []], [count($ask), $odd]);
        }
    } finally {
        $o->close();
    }
}

/**
 * Somebody divided the disk anew since he examined it and made a file system there, and then the beginning of the disk was lost: the second copy of the new table still stands at its end. What stood there before shows through, whole,
 * and the record's table would lead to it. Neither the operating table nor the sheet writes over that
 */
function testHippoOpNewer(): void
{
    foreach (['mbr', 'gpt'] as $label) {
        foreach (['no sector of its beginning is left' => 0, 'the MBR that guards a GPT still stands' => 512] as $how => $from) {
            $o = new HippoOpBench("hippo-op-newer-$label", $label);
            try {
                $size = (int) filesize($o->b->at['sdc'][0]);
                $at = "hippo op newer: $label, $how";
                $new = fn (array $parts) => $o->b->write('sdc', $size - 33 * 512, substr(hippoMakeGpt($parts, $size, 512, 'anew')[1], -33 * 512));
                $front = function () use ($o, $size, $from): void { $o->b->write('sdc', 0, str_repeat("\0", 32768)); $from > 0 && $o->b->write('sdc', 0, substr(hippoMakeGpt([[2048, 4096]], $size, 512, 'anew')[0], 0, $from)); $o->kernel('sdc'); };
                $blocks = array_column(hippoSheet(hippoOpRecord()['MODEL_SERIAL-disk1']), 1, 0);
                $try = function (string $block) use ($o, $blocks): string { $GLOBALS['hippoOpShell']($blocks['table']); $says = explode("\n", rtrim($GLOBALS['hippoOpShell']($block))); return end($says); };
                $len = intdiv(hippoWhyImage('xfs')['size'], 512);
                foreach (['laid out anew' => [[2048, intdiv($size, 512) - 8192]], 'a second partition came behind it' => [[64, $len - 4096], [$len - 2048, $len]]] as $what => $parts) {
                    $front();
                    $new($parts);
                    $sum = $o->sum();
                    same("$at, $what: nothing is written", ['other', [], 'gone', 'forum', $sum], [$o->operate('disk1')['no'] ?? null, $o->kinds(), ($row = $o->shown('disk1'))['state'], $row['todo'], $o->sum()]);
                    same("$at, $what: … nor by the sheet", ['STOP', $sum], [$try($blocks['write']), $o->sum()]);
                }
                // the accident it is when the copy at the end is the record's own, or none
                $o->accident('sdc', 'zero');
                same("$at: no second copy at all: written back", null, $o->operate('disk1')['no'] ?? null);
                if ($label === 'gpt' && $from === 0) {
                    $front();
                    same("$at: the record's own second copy: written back", [null, 'OK'], [$o->operate('disk1')['no'] ?? null, (function () use ($front, $try, $blocks) { $front(); return $try($blocks['write']); })()]);
                }
            } finally {
                $o->close();
            }
        }
    }

    // a GPT of long ago at the end of a disk with an MBR: it stood there when all was well, and it is nobody's news
    $old = null;
    $o = new HippoOpBench('hippo-op-newer-old', 'mbr', [], function (HippoOpBench $o) use (&$old): void { $size = (int) filesize($o->b->at['sdc'][0]); $old = substr(hippoMakeGpt([[2048, 4096]], $size, 512, 'longago')[1], -33 * 512); $o->b->write('sdc', $size - 33 * 512, $old); });
    try {
        $o->b->write('sdc', 0, str_repeat("\0", 32768));
        $o->kernel('sdc');
        same('hippo op newer: an old GPT at the end of a disk with an MBR, and it was there all along: written back', [null, 'ok'], [$o->operate('disk1')['no'] ?? null, hippoOps()[0]['phase'] ?? null]);
        // a record from before he kept that: nobody knows, and it is no reason
        $f = json_decode((string) file_get_contents(hippoFlashFile()), true);
        unset($f['disks']['MODEL_SERIAL-disk1']['table']['over']);
        file_put_contents(hippoFlashFile(), json_encode($f));
        $o->b->write('sdc', 0, str_repeat("\0", 32768));
        $o->kernel('sdc');
        same('hippo op newer: … nor where the record doesn\'t say', null, $o->operate('disk1')['no'] ?? null);
    } finally {
        $o->close();
    }
}

/** What stands in a foreign table's partition: a FAT is somebody's too; what is left of a file system from before is nobody's as long as the record's own stands there whole */
function testHippoOpLeftovers(): void
{
    $o = new HippoOpBench('hippo-op-leftovers');
    try {
        $size = (int) filesize($o->b->at['sdc'][0]);
        $at = HIPPO_MIB;
        $was = (string) file_get_contents($o->b->at['sdc'][0], false, null, $at, HIPPO_MIB);
        $see = function () use ($o): array { $o->job('look'); $r = $o->shown('disk1'); return [$r['state'], $r['cant']]; };
        $o->accident('sdc', 'foreign');
        same('hippo op leftovers: a foreign table, and nothing in its partition', ['gone', null], $see());
        foreach (['FAT12' => [54, 'FAT12   '], 'FAT16' => [54, 'FAT16   '], 'FAT32' => [82, 'FAT32   '], 'LVM' => [512, 'LABELONE'], 'swap' => [4086, 'SWAPSPACE2'], 'ext4' => [1080, "\x53\xef"]] as $what => [$place, $bytes]) {
            $o->b->write('sdc', $at + $place, $bytes);
            same("hippo op leftovers: … a $what begins there: somebody made it", ['changed', 'other'], $see());
            $o->b->write('sdc', $at, $was);
        }
        // the last label of a ZFS from long ago, at the end of that partition
        $zfs = hippoWhyImage('zfs');
        $end = (intdiv($size, 512) - 8192 + 1) * 512;
        $len = intdiv($end - $at, HIPPO_ZFS_LABEL) * HIPPO_ZFS_LABEL;
        $keep = (string) file_get_contents($o->b->at['sdc'][0], false, null, $at + $len - HIPPO_ZFS_LABEL, HIPPO_ZFS_LABEL);
        $o->b->write('sdc', $at + $len - HIPPO_ZFS_LABEL, hippoWhyLabelAt(substr($zfs['start'], 0, HIPPO_ZFS_LABEL), $len - HIPPO_ZFS_LABEL));
        same('hippo op leftovers: the last label of an old ZFS shows through: that is nobody\'s, and the record\'s own stands whole', ['gone', null], $see());
        $own = (string) file_get_contents($o->b->at['sdc'][0], false, null, 32768, 4096);
        $o->b->write('sdc', 32768, str_repeat("\0", 4096));
        same('hippo op leftovers: … and where the record\'s own isn\'t whole, it counts', 'changed', $see()[0]);
        $o->b->write('sdc', 32768, $own);
        $o->b->write('sdc', $at + $len - HIPPO_ZFS_LABEL, $keep);
        // the same old ZFS behind an encrypted disk
        [, $luks, , , $uuid] = hippoMade('luks2');
        $o->b->write('sdc', 32768, str_repeat("\0", HIPPO_MIB));
        $o->b->write('sdc', 32768, $luks);
        $f = json_decode((string) file_get_contents(hippoFlashFile()), true);
        $f['disks']['MODEL_SERIAL-disk1'] = ['luks' => true, 'uuid' => $uuid] + $f['disks']['MODEL_SERIAL-disk1'];
        file_put_contents(hippoFlashFile(), json_encode($f));
        $o->b->write('sdc', $at + $len - HIPPO_ZFS_LABEL, hippoWhyLabelAt(substr($zfs['start'], 0, HIPPO_ZFS_LABEL), $len - HIPPO_ZFS_LABEL));
        same('hippo op leftovers: … behind an encrypted disk', ['gone', null], $see());
    } finally {
        $o->close();
    }

    // an XFS of a single allocation group has no second sign: that is no reason, neither here nor on the sheet
    $o = new HippoOpBench('hippo-op-one-group');
    try {
        $sb = substr(hippoWhyImage('xfs')['start'], 0, 512);
        [$bs, $ag] = [unpack('N', substr($sb, 4, 4))[1], unpack('N', substr($sb, 84, 4))[1]];
        $one = hippoLong('xfs', $sb, $bs * $ag);
        $o->b->write('sdc', 32768, $one);
        $o->b->write('sdc', 32768 + $bs * $ag, str_repeat("\0", 4096));
        $o->accident('sdc', 'zero');
        $ill = $o->sum();
        $blocks = array_column(hippoSheet(hippoOpRecord()['MODEL_SERIAL-disk1']), 1, 0);
        $GLOBALS['hippoOpShell']($blocks['table']);
        $says = explode("\n", rtrim($GLOBALS['hippoOpShell']($blocks['write'])));
        same('hippo op one group: the sheet writes', ['OK', false], [end($says), $ill === $o->sum()]);
        $o->accident('sdc', 'zero');
        same('hippo op one group: he operates', [null, 'ok'], [$o->operate('disk1')['no'] ?? null, hippoOps()[0]['phase'] ?? null]);
    } finally {
        $o->close();
    }
}

/** One disk he stumbles over, or a place that can't be read: the others are looked at all the same, and nothing that was seen of a disk is forgotten while it is away */
function testHippoOpAway(): void
{
    $o = new HippoOpBench('hippo-op-away', 'gpt');
    try {
        $state = fn (): array => hippoOpState($GLOBALS['hippoPaths']);
        $o->accident('sdc', 'zero');
        $o->job('look');
        $was = $o->ini['disk1'];
        $gone = ['id' => '', 'device' => '', 'status' => 'DISK_NP'] + $was;
        same('hippo op away: seen with the array stopped: on the flash too', ['MODEL_SERIAL-disk1'], array_keys((array) (json_decode((string) file_get_contents(hippoFlashFile()), true)['hurt'] ?? [])));
        $o->ini['disk1'] = $gone;
        $o->again();
        foreach (['not looked at again' => false, 'looked at again' => true, '… and once more' => true] as $what => $look) {
            $look && $o->job('look');
            same("hippo op away: its place is empty, $what", [['disk1'], 'missing'], [array_column($state()['away'], 'name'), $state()['begin']['do']]);
        }
        $look = hippoOpDir() . '/look.json';
        unlink($look);
        $o->job('look');
        same('hippo op away: the server was started in between, and nothing of the look is left: still', 'missing', $state()['begin']['do']);
        $o->ini['disk1'] = $was;
        $o->again();
        unlink($look);
        $o->ini['disk1'] = $gone;
        $o->again();
        $o->job('look');
        $o->ini['disk1'] = $was;
        $o->again();
        same('hippo op away: it is back, and nobody looked: no yes', true, !in_array($state()['begin']['do'], ['start', 'unsure'], true));
        $o->job('look');
        $o->job('write', 'disk1', 'MODEL_SERIAL-disk1', (string) $o->shown('disk1')['look']['seen']);
        $o->job('look');
        same('hippo op away: operated on and looked at: nothing of it is left', ['start', [], []], [$state()['begin']['do'], $state()['away'], (array) (json_decode((string) file_get_contents(hippoFlashFile()), true)['hurt'] ?? [])]);

        // a flash that takes nothing: it is known from his last look alone, however often he looks at the others
        $o->accident('sdc', 'zero');
        $o->job('look');
        $o->ini['disk1'] = $gone;
        $o->again();
        foreach (['once', 'twice'] as $what) {
            file_put_contents(hippoFlashFile(), json_encode(['hurt' => []] + readJson(hippoFlashFile())));
            $o->job('look');
            same("hippo op away: taken out, the flash took nothing, the others looked at $what: still", [['disk1'], 'missing'], [array_column($state()['away'], 'name'), $state()['begin']['do']]);
        }
        $o->ini['disk1'] = $was;
        $o->again();
        $o->job('look');
        $o->job('write', 'disk1', 'MODEL_SERIAL-disk1', (string) $o->shown('disk1')['look']['seen']);
        $o->job('look');

        // he stumbles over one of them
        $o->accident('sdh', 'zero');
        $n = 0;
        $o->b->open['spot sdc'] = function () use (&$n): void { $n++ > 0 || throw new TypeError('no such thing'); };
        $o->job('look');
        same('hippo op away: one disk he stumbles over: that one isn\'t known, the other is', [['unknown', 'unread'], 'gone', null], [[$o->shown('disk1')['state'], $o->shown('disk1')['cant']], $o->shown('tank')['state'], hippoOpKept('look')['said']['no'] ?? null]);
    } finally {
        $o->close();
    }
}

/** The examination, where one place of a disk can't be read, or one disk makes him stumble: every other disk is examined, and a disk that begins to die gets its record all the same */
function testHippoExamSpot(): void
{
    foreach (['disk1' => 'sdc', 'tank' => 'sdh'] as $name => $dev) {
        $o = new HippoOpBench('hippo-exam-spot', 'gpt');
        try {
            $o->up();
            hippoFileChange(fn (array $f): array => ['disks' => []] + $f);
            file_put_contents(hippoFlashFile(), '{}');
            $n = 0;
            $o->b->open["spot $dev"] = function () use ($o, $dev, &$n): void { if (++$n > 1) { $o->b->say[$dev]['spot'] = [1, '']; } };                // its end can still be read, and nothing of what he asks for afterwards
            same("hippo exam spot: $name: it goes through", 0, $o->b->exam());
            $f = hippoFile();
            $e = $f['disks']["MODEL_SERIAL-$name"] ?? [];
            same("hippo exam spot: $name: its table and its mark are in the record, and whether he could operate isn't known", [true, true, ['unread' => true], [], 'ok'],
                [is_array($e['table'] ?? null), !empty($e['marks']), $e['proof'] ?? null, $f['last']['skipped'], $f['last']['how']]);
            unset($o->b->open["spot $dev"], $o->b->say[$dev]['spot']);
            $o->accident($dev, 'zero', false);
            $o->b->open["spot $dev"] = function () use ($o, $dev, &$n): void { if (++$n > 1) { $o->b->say[$dev]['spot'] = [1, '']; } };
            $n = 0;
            $o->b->exam();
            $x = hippoFileNow(hippoFile(), readCfg((string) $o->b->paths()['disks_ini'], true), time(), (string) $o->b->paths()['block'])[$name];
            same("hippo exam spot: $name: … its table goes, and he still can't read it there: examined again, nothing promised", ['gone', 'examine', 'unread'], [$x['state'], $x['todo'], $x['cant']]);
        } finally {
            $o->close();
        }
    }
    $o = new HippoOpBench('hippo-exam-stumbles', 'gpt');
    try {
        $o->up();
        hippoFileChange(fn (array $f): array => ['disks' => []] + $f);
        file_put_contents(hippoFlashFile(), '{}');
        $o->b->open['start sdc'] = function (): void { throw new TypeError('no such thing'); };
        same('hippo exam spot: he stumbles over one disk: the others are examined, that one is named, and he is through', [0, ['disk1'], 'partly', ['MODEL_SERIAL-parity', 'MODEL_SERIAL-tank'], null],
            [$o->b->exam(), hippoFile()['last']['skipped'], hippoFile()['last']['how'], (function () { $k = array_keys(array_filter(hippoFile()['disks'], fn (array $e): bool => is_array($e['table'] ?? null))); sort($k); return $k; })(), hippoExamRuns()]);
        $o->b->open = [];
        try {
            $o->b->exam([], [], null, fn () => throw new RuntimeException('ended'));
        } catch (RuntimeException) {
        }
        same('hippo exam spot: whatever ends him: nobody is told that he still reads', [false, null], [is_file(hippoExamSaid()), hippoExamRuns()]);
    } finally {
        $o->close();
    }
    same('hippo exam spot: how long a ZFS is, where nothing answered', [null, null], [hippoWhyBytes(null, 'zfs'), hippoWhyBytes(['zfs' => []], 'zfs')]);
}

/** Another table that leads to the same files, and a partition of the record is missing in it: nobody takes that over without a word. And what an older version wrote down of another table is asked anew, without an alarm */
function testHippoOpLost(): void
{
    foreach ([false, true] as $boots) {
        $at = 'hippo op lost' . ($boots ? ', Unraid starts from it' : '');
        $o = new HippoOpBench('hippo-op-lost', 'gpt');
        try {
            $size = (int) filesize($o->b->at['sdh'][0]);
            $len = intdiv(hippoWhyImage('zfs')['size'], 512);
            $own = [2048, 2047 + $len];
            $two = [2048 + $len, 2048 + $len + 2047];
            $lay = function (array $parts, string $id) use ($o, $size): void { $x = hippoMakeGpt($parts, $size, 512, $id); $o->b->write('sdh', 0, substr($x[0], 0, 17408)); $o->b->write('sdh', $size - 33 * 512, substr($x[1], -33 * 512)); $o->kernel('sdh'); };
            $is = function () use ($o): array { $x = hippoFileNow(hippoFile(), readCfg((string) $o->b->paths()['disks_ini'], true), time(), (string) $o->b->paths()['block'])['tank']; return [$x['state'], array_column(hippoLacks($x['e']), 0)]; };
            $parts = fn (): array => array_column(hippoFile()['disks']['MODEL_SERIAL-tank']['table']['parts'], 0);
            hippoFileChange(fn (array $f): array => ['disks' => []] + $f);
            $lay([$own, $two], 'both');
            $o->up();
            $o->b->exam();
            $boots && hippoFileChange(function (array $f): array { $f['disks']['MODEL_SERIAL-tank']['boots'] = true; return $f; });
            same("$at: both partitions are in the record", [[1, 2], ['ok', []]], [$parts(), $is()]);
            $lay([$own, $two], 'another-id');
            $o->b->exam();
            same("$at: other numbers alone: taken over without a word", [[1, 2], false], [$parts(), is_array(hippoFile()['disks']['MODEL_SERIAL-tank']['new'] ?? null)]);
            $lay([$own], 'one');
            $o->b->exam();
            $boots && hippoFileChange(function (array $f): array { $f['disks']['MODEL_SERIAL-tank']['boots'] = true; return $f; });
            same("$at: the second one is gone: the good table stays the good one, and what is missing is said", [[1, 2], ['alike', [2]]], [$parts(), $is()]);
            $x = hippoFileNow(hippoFile(), readCfg((string) $o->b->paths()['disks_ini'], true), time(), (string) $o->b->paths()['block']);
            $case = array_values(array_filter(hippoFiled(['file' => $x, 'tests' => []], 'tank', $x['tank']['d'] + ['id' => 'MODEL_SERIAL-tank'], 'tank', 'pool'), fn (array $c): bool => $c['sit'] === 'table_less'))[0] ?? [];
            same("$at: … on the board", $boots ? ['bad', false, ['@stay_op', '@diag_too', '@table_less']] : ['look', true, ['@table_less']], [$case['level'] ?? null, $case['board']['calm'] ?? null, array_column($case['board']['parts'] ?? [], 0)]);
            file_put_contents($GLOBALS['hippoEvents'] ?? "{$o->b->tmp}/events", "another start\n", FILE_APPEND);
            $o->b->exam();
            same("$at: … and another start of the array doesn't change that", [[1, 2], ['alike', [2]]], [$parts(), $is()]);
            hippoFileChange(fn (array $f): array => ['disks' => ['MODEL_SERIAL-tank' => hippoFileMine($f['disks']['MODEL_SERIAL-tank'])] + $f['disks']] + $f);
            same("$at: «That was me»: now it is the good one, and the one before it is kept", [[1], 'ok', true], [$parts(), $is()[0], in_array([1, 2], array_map(fn (array $w): array => array_column($w['parts'], 0), hippoFile()['disks']['MODEL_SERIAL-tank']['was']), true)]);
            // five harmless changes, and the table of the beginning is still there
            $first = hippoFile()['disks']['MODEL_SERIAL-tank']['table']['key'];
            foreach (['a', 'b', 'c', 'd'] as $id) { $lay([$own], $id); $o->b->exam(); }
            check("$at: harmless changes don't push an earlier table out", in_array($first, array_column(hippoFile()['disks']['MODEL_SERIAL-tank']['was'], 'key'), true));
        } finally {
            $o->close();
        }
    }

    // written down by a version that didn't ask where the other table leads
    $o = new HippoOpBench('hippo-op-asked');
    try {
        $o->up();
        $o->b->write('sdc', 440, 'mine');
        $o->kernel('sdc');
        $o->b->md(1, 'sdc', 32768, hippoWhyImage('xfs')['size']);
        $o->b->exam();
        $old = function (array $f): array { $e = &$f['disks']['MODEL_SERIAL-disk1']; $x = ['t' => time() - 60, 'boot' => hippoBoot(), 'run' => 'before', 'with' => ['uuid' => '', 'fs' => 'xfs', 'part' => 1, 'psize' => 1]] + array_diff_key($e['new'] ?? $e['table'], ['leads' => 1, 'lost' => 1]); $e['new'] = ['key' => 'another'] + $x; unset($e['proof']); return $f; };
        hippoFileChange($old);
        $x = hippoFileNow(hippoFile(), readCfg((string) $o->b->paths()['disks_ini'], true), time(), (string) $o->b->paths()['block']);
        same('hippo op asked: an older version wrote another table down: the next examination is asked, and nothing else', ['asked', 'examine'], [$x['disk1']['state'], $x['disk1']['todo']]);
        $case = array_values(array_filter(hippoFiled(['file' => $x, 'tests' => []], 'disk1', $x['disk1']['d'] + ['id' => 'MODEL_SERIAL-disk1'], 'disk1', 'array'), fn (array $c): bool => str_starts_with($c['sit'], 'table_')))[0] ?? [];
        same('hippo op asked: … no alarm, and nobody stops the array for it', ['table_asked', 'look', true, ['@stay_op', '@exam_ask']], [$case['sit'] ?? null, $case['level'] ?? null, $case['board']['calm'] ?? null, array_column($case['board']['parts'] ?? [], 0)]);
        $o->b->exam();
        same('hippo op asked: … examined: it leads to the same files, all is well', 'alike', hippoFileNow(hippoFile(), readCfg((string) $o->b->paths()['disks_ini'], true), time(), (string) $o->b->paths()['block'])['disk1']['state']);
    } finally {
        $o->close();
    }

    // examined by an old version alone, and the array is stopped: the sheet's blocks go, so the sheet is named
    $o = new HippoOpBench('hippo-op-early');
    try {
        $f = json_decode((string) file_get_contents(hippoFlashFile()), true);
        unset($f['disks']['MODEL_SERIAL-disk1']['ran']);
        file_put_contents(hippoFlashFile(), json_encode($f));
        $o->ini['disk1']['fsStatus'] = 'Stopped';
        $o->again();
        $o->accident('sdc', 'zero');
        $o->job('look');
        same('hippo op early: the sheet can, and he says so', ['gone', 'early', 'sheet'], [($r = $o->shown('disk1'))['state'], $r['cant'], $r['todo']]);
        $f['disks']['MODEL_SERIAL-disk1']['besides'] = [[null, 'x', 0]];
        file_put_contents(hippoFlashFile(), json_encode($f));
        same('hippo op early: … not where its blocks would stop', 'forum', $o->shown('disk1')['todo']);
    } finally {
        $o->close();
    }
}

/** The stick takes nothing more once the disk is written: what came of it is known all the same, as long as the server runs */
function testHippoOpLate(): void
{
    $o = new HippoOpBench('hippo-op-late');
    try {
        $stick = fn (bool $takes) => $GLOBALS['hippoOpFlash'] = fn (array $c): array => $takes || !in_array(hippoOpLog(), $c, true) && !in_array('if=' . hippoOpLog(), $c, true) ? run($c, 60, 4 * HIPPO_MIB) : [1, ''];
        $log = null;
        $fail = function () use ($stick, &$log): void { $stick(false); $log = (string) file_get_contents(hippoOpLog()); };
        $old = function () use ($stick, &$log): void { file_put_contents(hippoOpLog(), $log); $stick(true); };          // … and what it has is what it had before
        $op = fn (): array => array_intersect_key(hippoOpState($GLOBALS['hippoPaths'])['ops'][0], ['phase' => 1, 'broken' => 1, 'undo' => 1]);
        $o->accident('sdc', 'zero');
        $o->before['write'] = $fail;
        same('hippo op late: written, and the log stays behind: said', [null, false], [($s = $o->operate('disk1'))['no'] ?? null, $s['log'] ?? null]);
        $old();
        same('hippo op late: the log says «in the middle», he knows better, and the way back is open', ['writing', ['phase' => 'ok', 'broken' => false, 'undo' => null]], [json_decode($log, true)['ops'][0]['phase'], $op()]);
        $o->before = ['undo' => $fail];
        same('hippo op late: taken back, and the log stays behind again', [null, false], [($s = $o->job('undo', hippoOps()[0]['op']))['no'] ?? null, $s['log'] ?? null]);
        $old();
        same('hippo op late: no «broken off»: it is taken back whole', ['undone', false], [$op()['phase'], $op()['broken']]);
        $o->before = [];
        $o->operate('disk1');
        same('hippo op late: the next entry brings the flash up to date, and the one in RAM is gone', [['ok', 'undone'], []], [array_column(json_decode((string) file_get_contents(hippoOpLog()), true)['ops'], 'phase'), hippoOpKept('late')]);

        // the stick is away altogether, its log with it: what was done isn't forgotten
        $o->job('undo', hippoOps()[0]['op']);
        $o->before['write'] = $fail;
        $o->operate('disk1');
        unlink(hippoOpLog());
        same('hippo op late: no log to be read at all: the operation still stands there, and how it ended', ['ok', false, null], array_values($op()));
        $old();

        // … and after a restart nobody knows any more what he left on the disk: it is in order, and the page says why there is no way back
        $o->before = [];
        unlink(hippoOpDir() . '/late.json');
        $o->job('look');
        same('hippo op late: what the disk looked like after the writing is lost: in order, and no way back, with its reason', ['ok', false, 'nothing'], array_values($op()));
        foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
            check("hippo op late: … which is a sentence on the page ($l)", is_string(json_decode((string) file_get_contents(dirname(__DIR__) . "/public/desks/hippocrash/lang/$l.json"), true)['op.no_undo.nothing'] ?? null));
        }
    } finally {
        $o->close();
    }

    // ended after the undoing wrote, before he could say so: broken off, until the next look finds the disk as it was to be
    $o = new HippoOpBench('hippo-op-late-undo', 'gpt');
    try {
        $op = fn (): array => array_intersect_key(hippoOpState($GLOBALS['hippoPaths'])['ops'][0], ['phase' => 1, 'broken' => 1]);
        $o->accident('sdc', 'foreign');
        $ill = $o->sum();
        $tell = $GLOBALS['hippoOpTell'];
        $o->operate('disk1');
        $GLOBALS['hippoOpTell'] = function (): int { throw new RuntimeException('ended here'); };
        try { $o->job('undo', hippoOps()[0]['op']); } catch (RuntimeException) { }
        $GLOBALS['hippoOpTell'] = $tell;
        same('hippo op late: ended right after the undoing: in the middle, as far as he knows', ['undoing', $ill], [hippoOps()[0]['phase'], $o->sum()]);
        $o->kernel('sdc');
        hippoOpNote(['since' => hippoOps()[0]['since'] - 1] + hippoOps()[0]);              // a second ago: he was started again
        $last = (int) filesize($o->b->at['sdc'][0]) - 512;
        $byte = (string) file_get_contents($o->b->at['sdc'][0], false, null, $last, 512);
        $o->b->write('sdc', $last, str_repeat('x', 512));
        $o->job('look');
        same('hippo op late: … its last sector is another: then it stays broken off', ['undoing', true], array_values($op()));
        $o->b->write('sdc', $last, $byte);
        $o->job('look');
        same('hippo op late: … he looks, and the disk is what it was before he came: taken back, not broken off', ['undone', false], array_values($op()));
    } finally {
        $o->close();
    }
}

/** A ZFS label that says its disk is this long, with its checksum right */
function hippoLongLabel(string $label, int $at, int $bytes): string
{
    $b = preg_replace_callback('/(\0\0\0\x05asize\0\0\0.{8}).{8}/s', fn (array $m): string => $m[1] . pack('J', $bytes - 18 * HIPPO_ZFS_LABEL), substr($label, 16384, 114688 - 32), 1, $n);
    return $n === 1 ? hippoWhyLabelAt(substr_replace($label, (string) $b, 16384, 114688 - 32), $at) : '';
}

/** Another table that leads to the very same file system, and it fits in: somebody laid the disk out anew, and it is well. Encrypted: one no shorter than it was says that */
function testHippoOpMine(): void
{
    $o = new HippoOpBench('hippo-op-mine');
    try {
        $len = intdiv(hippoWhyImage('xfs')['size'], 512);
        $set = function (int $first, int $n) use ($o): void { $o->b->write('sdc', 0, substr(hippoMakeMbr($first, $n, 'mine')[0], 0, 512)); $o->kernel('sdc'); };
        foreach (['as long' => [64, $len, 'mine'], 'longer' => [64, $len + 1024, 'mine'], 'shorter than the file system' => [64, $len - 8, null], 'as long, and somewhere else' => [2048, $len, null]] as $what => [$first, $n, $no]) {
            $set($first, $n);
            $sum = $o->sum();
            $o->job('look');
            same("hippo op mine: another table, its partition $what: what the page says", ['other', $no], [$o->shown('disk1')['look']['state'], $o->shown('disk1')['look']['no']]);
            $no !== null && same("hippo op mine: … and the click does nothing", ['mine', [], $sum], [$o->operate('disk1')['no'] ?? null, $o->kinds(), $o->sum()]);
        }
        [, $luks, , , $uuid] = hippoMade('luks2');
        $o->b->write('sdc', 32768, str_repeat("\0", HIPPO_MIB));
        $o->b->write('sdc', 32768, $luks);
        $x = json_decode((string) file_get_contents(hippoFlashFile()), true);
        $x['disks']['MODEL_SERIAL-disk1'] = ['luks' => true, 'uuid' => $uuid] + $x['disks']['MODEL_SERIAL-disk1'];
        file_put_contents(hippoFlashFile(), json_encode($x));
        foreach (['as long' => [$len, 'mine'], 'longer' => [$len + 1024, 'mine'], 'shorter' => [$len - 8, null], 'past the disk\'s end, so no table at all' => [1 << 30, null, 'gone']] as $what => $x) {
            [$n, $no] = $x;
            $set(64, $n);
            $o->job('look');
            same("hippo op mine: encrypted, another table, its partition $what", [$x[2] ?? 'other', $no, true], [$o->shown('disk1')['look']['state'], $o->shown('disk1')['look']['no'], $o->shown('disk1')['luks']]);
        }
        // today's table says nothing of it any more: the second copy of a GPT still does, and the kernel that works with the partitions from before
        $size = (int) filesize($o->b->at['sdc'][0]);
        $second = fn (int $n) => $o->b->write('sdc', $size - 33 * 512, substr(hippoMakeGpt([[64, 63 + $n]], $size, 512, 'mine')[1], -33 * 512));
        foreach (['as long' => [$len, null], 'longer' => [$len + 1024, 'long']] as $what => [$n, $no]) {
            $o->accident('sdc', 'zero');
            $second($n);
            $o->job('look');
            same("hippo op mine: encrypted, the table gone but for a second copy that isn't the record's, the partition there $what", ['gone', 'other'], [$o->shown('disk1')['look']['state'], $o->shown('disk1')['look']['no']]);
            $set(2048, 4096);
            $o->job('look');
            same("hippo op mine: … and another tool's table before it", ['other', 'other'], [$o->shown('disk1')['look']['state'], $o->shown('disk1')['look']['no']]);
            $set(64, $n);
            $o->accident('sdc', 'zero', false);
            $o->job('look');
            same("hippo op mine: encrypted, the table gone, the kernel still works with a partition $what", ['gone', $no], [$o->shown('disk1')['look']['state'], $o->shown('disk1')['look']['no']]);
            $set(64, $len);
            $o->b->write('sdc', 0, substr(hippoMakeMbr(64, $n, 'mine')[0], 0, 512));
            $o->job('look');
            same("hippo op mine: encrypted, another table the kernel knows nothing of yet, the partition there $what", ['other', 'mine'], [$o->shown('disk1')['look']['state'], $o->shown('disk1')['look']['no']]);
        }
    } finally {
        $o->close();
    }
}

/** What he says afterwards is what stands on the disk, whatever became of a block, the process or the log */
function testHippoOpTruth(): void
{
    $o = new HippoOpBench('hippo-op-truth', 'gpt');
    try {
        $whole = $o->sum();
        $ops = fn (): array => hippoOpState($GLOBALS['hippoPaths'])['ops'][0];
        $flash = fn (array $c): array => run($c, 60, 4 * HIPPO_MIB);

        $o->accident('sdh', 'zero');
        $ill = $o->sum();
        // the block says STOP, and all of it stands there
        $o->instead['write'] = ['dd if=$GOOD-end of=$DISK', 'dd if=$GOOD-end of=$DISK bs=64K oflag=seek_bytes seek=$AT conv=fdatasync,notrunc && false if=$GOOD-end of=$DISK'];
        same('hippo op truth: the block stops after it wrote all of it: the table is back', [null, 'ok', $whole], [$o->operate('tank')['no'] ?? null, $ops()['phase'], $o->sum()]);
        $o->instead = [];
        $o->job('undo', hippoOps()[0]['op']);
        // the last of the sheet's blocks sees something else than he does: nobody is told that all is well
        $o->instead['look'] = ['cmp -n', 'false -n'];
        same('hippo op truth: the last block doesn\'t agree: not «back»', ['half', 'half', null], [$o->operate('tank')['no'] ?? null, $ops()['phase'], $ops()['undo']]);
        $o->instead = [];
        same('hippo op truth: (taken back)', [null, $ill], [$o->job('undo', hippoOps()[0]['op'])['no'] ?? null, $o->sum()]);

        // the process dies right after the write: the disk is looked at all the same, and the page says what stands there
        $shell = $GLOBALS['hippoOpShell'];
        $GLOBALS['hippoOpShell'] = function (string $block) use ($shell, $o): string { $out = $shell($block); if ($o->kind($block) === 'write') { throw new RuntimeException('killed'); } return $out; };
        $said = $o->operate('tank');
        $GLOBALS['hippoOpShell'] = $shell;
        same('hippo op truth: killed after the write: «interrupted», and the page shows the table is back, though nobody told the kernel', ['failed', 'writing', 'reboot', false, 'ok', $whole], [$said['no'] ?? null, hippoOps()[0]['phase'], $ops()['phase'], $ops()['broken'], $o->shown('tank')['look']['state'], $o->sum()]);
        $x = json_decode((string) file_get_contents(hippoOpDir() . '/look.json'), true);
        file_put_contents(hippoOpDir() . '/look.json', json_encode(['boot' => 'an-earlier-start', 'start' => 'an-earlier-start'] + $x));
        same('hippo op truth: … a look from before the server\'s last start says nothing of today', ['writing', true, null, null], [$ops()['phase'], $ops()['broken'], $o->shown('tank')['look'], hippoOpState($GLOBALS['hippoPaths'])['at']]);
        file_put_contents(hippoOpDir() . '/look.json', json_encode(['disks' => ['MODEL_SERIAL-tank' => ['at' => hippoOps()[0]['at'] - 5] + $x['disks']['MODEL_SERIAL-tank']]] + $x));
        same('hippo op truth: … nor does one from before the operation', ['writing', true], [$ops()['phase'], $ops()['broken']]);
        $o->job('look');

        // the log takes nothing more once it is written
        $o->accident('sdh', 'zero');
        $o->before['write'] = function () use ($flash): void { $GLOBALS['hippoOpFlash'] = fn (array $c): array => in_array('if=' . hippoOpLog(), $c, true) ? [1, ''] : $flash($c); };
        $said = $o->operate('tank');
        same('hippo op truth: the log fails after the write: the table is back, and that the log isn\'t is said too', [null, false, $whole], [$said['no'] ?? null, $said['log'] ?? null, $o->sum()]);
        unset($GLOBALS['hippoOpFlash']);
        $o->before = ['undo' => $o->before['write']];
        $said = $o->job('undo', hippoOps()[0]['op']);
        same('hippo op truth: … the same on the way back', [null, false, $ill], [$said['no'] ?? null, $said['log'] ?? null, $o->sum()]);
        unset($GLOBALS['hippoOpFlash']);
        $o->before = [];
        same('hippo op truth: with a log that takes it nothing is said of it', [null, true], [($s = $o->operate('tank'))['no'] ?? null, $s['log'] ?? null]);
        $op = hippoOps()[0]['op'];

        // on the way back: noted first; the block stops by itself when a backup isn't what it was
        $then = $file = $text = null;
        $o->before['undo'] = function (HippoOpBench $o) use (&$then, &$file, &$text): void { $then = hippoOps()[0]['phase']; $file = "{$o->room}/boot/" . hippoOps()[0]['back']['end']['file']; $text = (string) file_get_contents($file); file_put_contents($file, strrev($text) . 'x'); };
        $said = $o->job('undo', $op);
        same('hippo op truth: the way back is in the log before it begins; the block looks at the backup itself and stops: nothing was written, and he says so', ['undoing', 'block', 'ok', $whole], [$then, $said['no'] ?? null, $ops()['phase'], $o->sum()]);
        $o->before = [];
        file_put_contents((string) $file, $text);
        $block = hippoOpBack($e = hippoOpRecord()['MODEL_SERIAL-tank'], hippoOps()[0]['back'], $GLOBALS['hippoPaths']);
        foreach (['another size' => hippoOpBack(['size' => $e['size'] + 512] + $e, hippoOps()[0]['back'], $GLOBALS['hippoPaths']), 'another beginning' => str_replace(hippoOps()[0]['back']['start']['md5'], str_repeat('0', 32), $block), 'another end' => str_replace(hippoOps()[0]['back']['end']['md5'], str_repeat('0', 32), $block)] as $what => $b) {
            same("hippo op truth: the block on the way back stops by itself: $what", [true, $whole], [str_ends_with(rtrim($shell($b)), 'STOP'), $o->sum()]);
        }

        foreach (['START', 'END'] as $end) {
            $o->instead['undo'] = ["dd if=\$$end of=\$DISK", "true if=\$$end of=\$DISK"];
            same("hippo op truth: the way back wrote all but the $end: «half», never «undone»", ['undo_half', 'undo_half'], [$o->job('undo', hippoOps()[0]['op'])['no'] ?? null, hippoOps()[0]['phase']]);
            $o->instead = [];
            $end === 'START' && same('hippo op truth: (whole again)', [null, $whole], [$o->operate('tank')['no'] ?? null, $o->sum()]);
        }
        $o->accident('sdh', 'zero');
        // the block says OK, and this disk is as it was
        $now = $o->sum();
        $o->instead['write'] = [['dd if=$GOOD-start of=$DISK', 'dd if=$GOOD-end of=$DISK'], ['true if=$GOOD-start of=$DISK', 'true if=$GOOD-end of=$DISK']];
        same('hippo op truth: the block says OK and nothing changed here: «astray», not «written» and not «half»', ['astray', 'astray', 'nothing', $now], [$o->operate('tank')['no'] ?? null, $ops()['phase'], $ops()['undo'], $o->sum()]);
        $o->instead = [];
        same('hippo op truth: … and it isn\'t done again: its name leads to another disk', ['unsure', [], $now, 'unsure'], [$o->operate('tank')['no'] ?? null, $o->kinds(), $o->sum(), $o->shown('tank')['cant']]);
        $GLOBALS['hippoBoot'] = 'boot-2';
        same('hippo op truth: … until the server started anew', null, $o->shown('tank')['cant']);
    } finally {
        unset($GLOBALS['hippoOpFlash']);
        $o->close();
    }
}

/** What is noted down stands on the flash itself before the disk is touched, and writing it down may take its time: everything is asked once more after it, in both directions */
function testHippoOpNotes(): void
{
    $o = new HippoOpBench('hippo-op-notes', 'gpt');
    try {
        $real = fn (array $c): array => run($c, 60, 4 * HIPPO_MIB);
        $o->accident('sdh', 'zero');
        $ill = $o->sum();
        $asked = [];
        // [what is asked of the flash, for which file]
        $ask = fn (array $c): array => match (true) {
            $c[0] === 'sync' && $c[1] === '-f' => ['handed over', (string) $c[2]],
            $c[0] === 'sync' => ['written down' . (($c[2] ?? '') === dirname((string) $c[1]) ? ' with its folder' : ''), (string) $c[1]],
            default => ['read' . (in_array('iflag=direct', $c, true) ? '' : ' from memory'), substr((string) $c[1], 3)],
        };
        $GLOBALS['hippoOpFlash'] = function (array $c) use (&$asked, $real, $ask): array { [$how, $file] = $ask($c); $asked[] = "$how: " . (str_ends_with($file, '.img') ? 'backup' : 'log'); return $real($c); };
        $said = $o->operate('tank');
        $asked = array_values(array_unique($asked));
        same('hippo op notes: the backup, then the log: handed over to the flash, written down there for good, and read past every memory', [null, ['handed over: backup', 'written down with its folder: backup', 'read: backup', 'handed over: log', 'written down with its folder: log', 'read: log']],
            [$said['no'] ?? null, array_values(array_filter($asked, fn (string $x): bool => !str_contains($x, 'memory')))]);
        $good = $o->sum();
        $o->job('undo', hippoOps()[0]['op']);

        $is = fn (array $c, string $how, string $end): bool => str_starts_with($ask($c)[0], $how) && str_ends_with($ask($c)[1], $end);
        foreach (['the log can\'t be handed over' => ['handed', 'ops.json', [1, ''], 'log'], 'the flash doesn\'t write the log down' => ['written', 'ops.json', [1, ''], 'log'], 'the log reads otherwise than it was written' => ['read', 'ops.json', [0, '{}'], 'log'],
                  'the backup can\'t be handed over' => ['handed', '-end.img', [1, ''], 'save'], 'the flash doesn\'t write the backup down' => ['written', '-end.img', [1, ''], 'save'], 'the backup reads otherwise' => ['read', '-start.img', [0, 'x'], 'save']] as $what => [$how, $end, $answer, $no]) {
            $GLOBALS['hippoOpFlash'] = fn (array $c): array => $is($c, $how, $end) ? $answer : $real($c);
            same("hippo op notes: $what: nothing is written", [$no, false, $ill], [$o->operate('tank')['no'] ?? null, in_array('write', $o->kinds(), true), $o->sum()]);
            $no === 'log' && same("hippo op notes: $what: … and what reached the log all the same says that it wasn't done, not «interrupted»", ['stop', 'log'], [hippoOps()[0]['phase'], hippoOps()[0]['no']]);
        }
        // a flash that can't be read past the memory: once more, as it can
        $GLOBALS['hippoOpFlash'] = fn (array $c): array => in_array('iflag=direct', $c, true) ? [1, ''] : $real($c);
        same('hippo op notes: a flash that can\'t be read that way is read as it can', [null, $good], [$o->operate('tank')['no'] ?? null, $o->sum()]);
        $op = hippoOps()[0]['op'];

        // the array starts while the log is being written
        $starts = function (string $phase) use ($o, $real): void {
            $GLOBALS['hippoOpFlash'] = function (array $c) use ($o, $real, $phase): array {
                if (str_ends_with((string) end($c), 'ops.json') && hippoOps()[0]['phase'] === $phase) { $o->var['fsState'] = 'Starting'; $o->again(); }
                return $real($c);
            };
        };
        $starts('undoing');
        $said = $o->job('undo', $op);
        $GLOBALS['hippoOpFlash'] = $real;
        same('hippo op notes: the array starts while the way back is noted: nothing is written, and the log says so again', ['array', [], 'ok', $good], [$said['no'] ?? null, $o->kinds(), hippoOps()[0]['phase'], $o->sum()]);
        $o->var['fsState'] = 'Stopped';
        $o->again();
        // … and the log doesn't take the way back
        $GLOBALS['hippoOpFlash'] = fn (array $c): array => $is($c, 'written', 'ops.json') ? [1, ''] : $real($c);
        same('hippo op notes: the way back can\'t be noted: nothing is written', ['log', [], $good], [$o->job('undo', $op)['no'] ?? null, $o->kinds(), $o->sum()]);
        $GLOBALS['hippoOpFlash'] = $real;
        $o->job('look');
        same('hippo op notes: … once it takes it again it goes', [null, $ill], [$o->job('undo', $op)['no'] ?? null, $o->sum()]);
        $starts('writing');
        same('hippo op notes: the array starts while the operation is noted: nothing is written', ['array', false, 'stop', $ill], [$o->operate('tank')['no'] ?? null, in_array('write', $o->kinds(), true), hippoOps()[0]['phase'], $o->sum()]);
    } finally {
        unset($GLOBALS['hippoOpFlash']);
        $o->close();
    }
}

/** A stick keeps what it is given in a memory of its own, and only an fsync has it written down there: before the block that writes, for both backups and the log. A real FAT on a loop, and the kernel counts how often it was told */
function testHippoOpFlush(): void
{
    $o = new HippoOpBench('hippo-op-flush', 'gpt');
    $sh = function (string $cmd): ?string { exec("$cmd 2>&1", $out, $exit); return $exit === 0 ? trim(implode("\n", $out)) : null; };
    $img = escapeshellarg("{$o->b->tmp}/stick.img");
    $boot = "{$o->room}/boot";
    $loop = $on = null;
    try {
        if (PHP_OS_FAMILY === 'Linux' && posix_geteuid() === 0 && is_executable('/sbin/mkfs.vfat') && is_executable('/sbin/losetup')) {
            $loop = $sh("truncate -s 64M $img && /sbin/mkfs.vfat $img >/dev/null && /sbin/losetup -f --show $img");
            $on = $loop === null ? null : $sh('mount -t vfat -o noatime,flush ' . escapeshellarg($loop) . ' ' . escapeshellarg($boot));
        }
        if ($on === null) {
            check('hippo op flush: no loop device here (root and mkfs.vfat needed): not looked at', true);
            return;
        }
        $GLOBALS['hippoOpLog'] = "$boot/ops.json";
        $told = fn (): int => (int) (preg_split('/\s+/', trim((string) file_get_contents('/sys/block/' . basename((string) $loop) . '/stat')))[15] ?? 0);
        $n = [];
        foreach (['save', 'write', 'undo'] as $k) {
            $o->before[$k] = function () use (&$n, $told, $k): void { $n[$k] = $told(); };
        }
        $o->accident('sdh', 'zero');
        $ill = $o->sum();
        same('hippo op flush: with a boot drive of FAT: operated', [null, 'ok'], [$o->operate('tank')['no'] ?? null, hippoOps()[0]['phase']]);
        check('hippo op flush: both backups and the log are written down for good before the disk is touched', $n['write'] - $n['save'] >= 3);
        $op = hippoOps()[0];
        $at = $told();
        same('hippo op flush: … taken back', [null, $ill], [$o->job('undo', $op['op'])['no'] ?? null, $o->sum()]);
        check('hippo op flush: … the log of that as well', $n['undo'] > $at);
        $e = hippoOpRecord()['MODEL_SERIAL-tank'];
        $was = array_map(fn (array $f): string => (string) file_get_contents("$boot/{$f['file']}"), $op['saves']);
        foreach (['the log' => fn () => hippoOpNote($op), 'a backup' => fn () => hippoOpSaves("$boot/{$op['saves']['start']['file']}", hippoTableRaw($e['table'], $e['size']), $was)] as $what => $do) {
            $at = $told();
            $did = $do();
            same("hippo op flush: $what: there, and the flash was told to write it down", [true, true], [is_array($did), $told() > $at]);
        }
    } finally {
        $on === null || $sh('umount ' . escapeshellarg($boot));
        $loop === null || $sh('/sbin/losetup -d ' . escapeshellarg($loop));
        $o->close();
    }
}

/** What was still to be done afterwards is asked anew every time, for it may be done by then: the restart, the parity check. And what he saw counts only until the array is started */
function testHippoOpSince(): void
{
    $o = new HippoOpBench('hippo-op-since', 'gpt');
    try {
        $state = fn (): array => hippoOpState($GLOBALS['hippoPaths']);
        $op = fn (): array => $state()['ops'][0];
        $o->accident('sdc', 'foreign');
        $o->told = 1;
        same('hippo op since: the kernel took nothing in: restart once', [null, 'reboot', 'reboot'], [$o->operate('disk1')['no'] ?? null, hippoOps()[0]['phase'], $op()['phase']]);
        $o->kernel('sdc');
        same('hippo op since: … once it knows the good partitions no word of it', ['reboot', 'ok'], [hippoOps()[0]['phase'], $op()['phase']]);
        same('hippo op since: taken back, and the kernel took nothing in again: restart once', [null, 'undone', false], [$o->job('undo', hippoOps()[0]['op'])['no'] ?? null, $op()['phase'], $op()['told']]);
        $o->kernel('sdc');
        same('hippo op since: … the same', [false, true], [hippoOps()[0]['told'], $op()['told']]);
        $o->operate('disk1');
        $all = $o->ini;
        unset($o->ini['disk1']);
        $o->again();
        same('hippo op since: the disk isn\'t in the server any more: there is nothing to restart for', ['reboot', 'ok'], [hippoOps()[0]['phase'], $op()['phase']]);
        $o->ini = $all;
        $o->again();
        $o->told = 0;

        $at = hippoOps()[0]['at'];
        $check = ['sbSynced' => (string) ($at + 5), 'sbSynced2' => (string) ($at + 9), 'sbSyncExit' => '0', 'mdResyncPos' => '0'];
        $var = $o->var;
        foreach (['no check yet' => [[], true], 'one went through since' => [$check, false], 'one from before' => [['sbSynced' => (string) ($at - 5)] + $check, true], 'one is running' => [['mdResyncPos' => '4096'] + $check, true],
                  'one was broken off' => [['sbSyncExit' => '-4'] + $check, true], 'one began, the end is another\'s' => [['sbSynced2' => (string) ($at + 4)] + $check, true]] as $what => [$is, $want]) {
            $o->var = $is + $var;
            $o->again();
            same("hippo op since: the parity check is still to be made: $what", $want, $op()['parity']);
        }
        $o->var = $var;
        $o->again();
        $o->accident('sdc', 'foreign');
        $o->ini['parity']['status'] = 'DISK_INVALID';
        $o->again();
        same('hippo op since: a parity that isn\'t right anyway is built anew: no check', [null, false], [$o->operate('disk1')['no'] ?? null, $op()['parity']]);

        // the array was started, and stopped again: nobody knows what happened to the disks meanwhile
        $seen = fn (): array => [$state()['at'] !== null, $state()['said']['no'] ?? null, $o->shown('disk1')['look'] !== null, $o->shown('tank')['look'] !== null];
        $o->job('look');
        $o->job('write', 'disk1', 'MODEL_SERIAL-tank', str_repeat('0', 64));
        same('hippo op since: what he saw, and why he did nothing, are on the page', [true, 'changed', true, true], $seen());
        $o->var['sbEvents'] = '54';
        $o->again();
        same('hippo op since: … until the array was started', [false, null, false, false], $seen());
        $o->job('write', 'disk1', 'MODEL_SERIAL-tank', str_repeat('0', 64));
        same('hippo op since: why he did nothing now is told, and what he saw then doesn\'t come back with it', [false, 'changed', false, false], $seen());
        $o->var['sbEvents'] = '53';
        $o->again();
        $o->job('look');
        $o->var['sbEvents'] = '54';
        $o->again();
        $o->job('write', 'disk1', 'MODEL_SERIAL-disk1', str_repeat('0', 64));
        same('hippo op since: he looked at one of them anew: the others are still to be looked at', [false, 'changed', true, false], $seen());
    } finally {
        $o->close();
    }
}

/** The small things: signals, what the kernel has, no parity, a name taken at the disk's end alone, a self-test that begins late, files nobody knows of */
function testHippoOpSmall(): void
{
    $o = new HippoOpBench('hippo-op-small', 'gpt', ['parity' => ['device' => '']]);
    try {
        $p = $GLOBALS['hippoPaths'];
        $o->accident('sdc', 'foreign');
        $held = null;
        $o->before['write'] = function () use (&$held): void { $held = function_exists('pcntl_signal') ? array_map('pcntl_signal_get_handler', [SIGTERM, SIGINT, SIGHUP]) : [SIG_IGN, SIG_IGN, SIG_IGN]; };
        same('hippo op small: an array without a parity disk: no word of parity', [null, false], [$o->operate('disk1')['no'] ?? null, hippoOps()[0]['parity']]);
        same('hippo op small: while he writes he lets nobody end him gently', [SIG_IGN, SIG_IGN, SIG_IGN], $held);
        $parts = hippoOpRecord()['MODEL_SERIAL-disk1']['table']['parts'];
        same('hippo op small: the kernel has the good partitions, and no more: told', [true, false, false], [hippoOpTold('sdc', $parts, $p), hippoOpTold('sdc', [...$parts, [2, 999 * 512, 512]], $p), hippoOpTold('sdc', [], $p)]);

        $twin = ['twin' => true, 'place' => 'data', 'device' => 'sdc', 'id' => 'MODEL_SERIAL-disk1'];
        same('hippo op small: two disks with one serial, and nothing in the record: which one it is is the trouble, not the record', ['unsure', 'none'], [hippoOpCant(null, 'disk1', $twin, $p), hippoOpCant(null, 'disk1', ['twin' => false] + $twin, $p)]);

        $o->ini['tank']['status'] = 'DISK_WRONG';
        $o->again();
        same('hippo op small: «wrong» is the foreign table\'s doing on an array disk alone, a pool\'s disk that Unraid calls wrong is none of his', 'assigned', $o->shown('tank')['cant']);
        $o->ini['tank']['status'] = 'DISK_OK';
        $o->again();

        // two names of a disk's that are no disk: an NVMe's, and an sg the kernel says nothing of
        same('hippo op small: the other names a disk can be opened by', [true, false, true, false], [hippoOpRaw('/dev/ng0n1', '241:0', 'nvme0n1', '/x'), hippoOpRaw('/dev/ng1n1', '241:1', 'nvme0n1', '/x'), hippoOpRaw('/dev/sg9', '21:9', 'sdc', '/x'), hippoOpRaw('/dev/pts/1', '136:1', 'sdc', '/x')]);

        // only the backup of the end has its name taken
        $o->job('undo', hippoOps()[0]['op']);
        $sum = $o->sum();
        file_put_contents("{$o->b->tmp}/cmds/date", "#!/bin/bash\necho 20270101-130000\n");
        $base = (string) hippoSheetName(hippoOpRecord()['MODEL_SERIAL-disk1']);
        file_put_contents($mine = "{$o->room}/boot/$base-20270101-130000-end.img", 'mine');
        same('hippo op small: a backup of the disk\'s end is never written over either', ['save', 'mine', $sum], [$o->operate('disk1')['no'] ?? null, file_get_contents($mine), $o->sum()]);

        // files in /boot that no operation tells of
        $at = hippoOpState($p)['saves'];
        touch("{$o->room}/boot/$base-20270101-140000-start.img");
        touch("{$o->room}/boot/photo-2026-01-start.img");
        same('hippo op small: a backup the log doesn\'t know is named, one it knows and a stranger\'s file aren\'t', [[], ["$base-20270101-140000-start.img"]], [$at, hippoOpState($p)['saves']]);
        unlink("{$o->room}/boot/$base-20270101-140000-start.img");
        unlink($mine);

        // a self-test begins between the first look and the write
        file_put_contents("{$o->b->tmp}/cmds/date", "#!/bin/bash\necho 20270101-150000\n");
        $shell = $GLOBALS['hippoOpShell'];
        $GLOBALS['hippoOpShell'] = function (string $block) use ($shell, $o): string { $o->kind($block) === 'save' && $o->b->say['sdc']['about'] = [0, '{"smartctl":{},"ata_smart_data":{"self_test":{"status":{"value":249}}}}']; return $shell($block); };
        same('hippo op small: a self-test begins after the backup: nothing is written', ['test', false, $sum], [$o->operate('disk1')['no'] ?? null, in_array('write', $o->kinds(), true), $o->sum()]);

        // Unraid starts the array by itself: unless it says «no»
        $auto = function (?string $x) use ($o, $p): array { unset($o->var['startArray']); $x === null || $o->var['startArray'] = $x; $o->again(); return [hippoOpState($p)['auto'], hippoOpPage($p, [])['auto']]; };
        same('hippo op small: does the array start by itself', [[true, true], [false, false], [true, true]], [$auto('yes'), $auto('no'), $auto(null)]);

        // the data folder takes nothing: the agent goes on without a word
        $GLOBALS['hippoOpLogCopy'] = "{$o->b->tmp}/none/copy.json";
        $GLOBALS['hippoOpCopied'] = null;
        hippoOpTick();
        same('hippo op small: the log can\'t be copied: no error, and it is tried again', [null, false], [$GLOBALS['hippoOpCopied'], is_file($GLOBALS['hippoOpLogCopy'])]);
    } finally {
        $o->close();
    }
}

/** What he knows while the array still runs he says then, not after it was stopped; and once the table is back the consulting hours know it */
function testHippoOpAhead(): void
{
    $up = function (HippoOpBench $o): void { $o->b->ini($o->ini, ['startArray' => 'no']); };
    $row = fn (string $name): array => hippoFileNow(hippoFile(), readCfg((string) $GLOBALS['hippoPaths']['disks_ini'], true), time(), (string) $GLOBALS['hippoPaths']['block'])[$name] ?? [];
    $o = new HippoOpBench('hippo-op-ahead');
    try {
        $up($o);
        same('hippo op ahead: nothing speaks against it: nothing is said', [null, null, 'ok'], [$row('disk1')['cant'], $row('disk1')['todo'], $row('disk1')['state']]);
        $f = (string) file_get_contents(hippoFlashFile());
        $with = function (callable $do) use ($f, $row): ?string { $x = json_decode($f, true); $x['disks']['MODEL_SERIAL-disk1'] = $do($x['disks']['MODEL_SERIAL-disk1']); file_put_contents(hippoFlashFile(), json_encode($x)); $r = $row('disk1')['cant'] ?? null; file_put_contents(hippoFlashFile(), $f); return $r; };
        same('hippo op ahead: examined by an older version: first examine, now that it runs', ['examine', 'beside', 'flash'], [$with(fn (array $e): array => array_diff_key($e, ['ran' => 1])), $with(fn (array $e): array => ['besides' => [['', 'x', 0]]] + $e), $with(fn (array $e): array => ['table' => ['key' => 'old'] + $e['table']] + $e)]);
        unlink(hippoFlashFile());
        same('hippo op ahead: no copy of the record on the flash', 'flash', $row('disk1')['cant'] ?? null);
        file_put_contents(hippoFlashFile(), $f);

        // found while it ran, operated, started again: the record's word is old, and he knows it
        $o->accident('sdc', 'zero');
        $o->b->exam();
        same('hippo op ahead: its table is gone', ['gone', 'operate'], [$row('disk1')['state'], $row('disk1')['todo']]);
        $o->again();
        $op = $o->operate('disk1');
        $up($o);
        $board = fn (): array => array_map(fn (array $c): array => [$c['sit'], $c['level'], str_replace('@', '', implode(' ', array_column($c['board']['parts'], 0)))], array_column($o->b->lab->look($o->ini, time(), watchDisksPool('ok')), 'cases', 'name')['disk1']);
        $x = json_decode((string) file_get_contents(hippoOpLog()), true);
        $at = function (int $t) use (&$x, $row): string { $x['ops'][0]['at'] = $t; file_put_contents(hippoOpLog(), json_encode($x)); return $row('disk1')['state']; };
        $seen = (int) hippoFile()['disks']['MODEL_SERIAL-disk1']['seen'];
        same('hippo op ahead: written back after the last examination: the record\'s word is over; before it: not', [null, 'ok', 'gone'], [$op['no'] ?? null, $at($seen + 9), $at($seen - 9)]);
        $at($seen + 9);
        same('hippo op ahead: the consulting hours then: the disk is well, and no board of its own — what comes next stands with the operation', [[], ['files', 'examine', 'parity']], [$board(), array_column(hippoOpPage($GLOBALS['hippoPaths'], hippoFileNow(hippoFile(), readCfg((string) $GLOBALS['hippoPaths']['disks_ini'], true), time(), (string) $GLOBALS['hippoPaths']['block']))['ops'][0]['steps'], 'do')]);
        $at($seen - 9);
        same('hippo op ahead: … and without an operation: gone, copy first, then the operating table', [['table_gone', 'bad', 'stay_op format copy safe_op back_op']], $board());
        $x['ops'][0]['phase'] = 'undone';
        same('hippo op ahead: … nor after it was taken back', 'gone', $at($seen + 9));
    } finally {
        $o->close();
    }
}

/** The way back is open only while nothing happened to the disk, the array or the server since; then it says why not, and writes nothing */
function testHippoOpUndoNo(): void
{
    $cases = [
        'the server was restarted' => ['undo_boot', fn () => $GLOBALS['hippoBoot'] = 'boot-2', 'boot'],
        'the array was started since (Unraid\'s count moved on)' => ['undo_started', function (HippoOpBench $o) { $o->var['sbEvents'] = '54'; $o->again(); }, 'started'],
        'the array runs' => ['undo_started', function (HippoOpBench $o) { $o->var['sbEvents'] = '54'; $o->var['fsState'] = 'Started'; $o->again(); }, 'started'],
        'the array is starting' => ['array', function (HippoOpBench $o) { $o->var['fsState'] = 'Starting'; $o->again(); }, 'started'],
        'something was written to the disk (the kernel counts)' => ['undo_written', function (HippoOpBench $o) { $o->writes['sdc']++; $o->kernel('sdc'); }, 'written'],
        'the disk looks otherwise, though nobody counted' => ['undo_written', fn (HippoOpBench $o) => $o->b->write('sdc', 200000, 'x'), null],
        'the disk is gone' => ['undo_written', function (HippoOpBench $o) { unset($o->ini['disk1']); $o->again(); }, 'written'],
        'another disk is at its place' => ['changed', function (HippoOpBench $o) { $o->ini['disk1']['id'] = 'MODEL_OTHER'; $o->again(); }, 'written'],
        'somebody mounted it' => ['held_mount', fn (HippoOpBench $o) => file_put_contents("{$o->b->tmp}/proc/self/mountinfo", "31 22 8:33 / /mnt/disks/x rw - xfs /dev/sdc1 rw\n"), null],
        'the backup is gone' => ['undo_gone', fn (HippoOpBench $o) => array_map('unlink', glob("{$o->room}/boot/*.img")), null],
        'the backup is broken' => ['undo_gone', fn (HippoOpBench $o) => file_put_contents(glob("{$o->room}/boot/*-start.img")[0], str_repeat('y', 32768)), null],
        'Unraid counts errors on it' => ['errors', function (HippoOpBench $o) { $o->ini['disk1']['numErrors'] = '3'; $o->again(); }, null],
        'the disk doesn\'t answer' => ['unread', fn (HippoOpBench $o) => $o->b->say['sdc']['spot'] = [1, ''], null],
        'the array starts while the disk is read for the last time' => ['array', function (HippoOpBench $o) { $n = 0; $o->b->open['spot sdc'] = function () use ($o, &$n): void { if (++$n === 2) { $o->var['fsState'] = 'Starting'; $o->again(); } }; }, null],
        'the record has another table now' => ['changed', function (HippoOpBench $o) { $x = json_decode((string) file_get_contents(hippoFlashFile()), true); $x['disks']['MODEL_SERIAL-disk1']['table']['key'] = 'other'; file_put_contents(hippoFlashFile(), json_encode($x)); }, null],
    ];
    foreach ($cases as $what => [$no, $do, $says]) {
        $o = new HippoOpBench('hippo-op-undo');
        try {
            $o->accident('sdc', 'zero');
            $was = $o->operate('disk1')['no'] ?? null;
            $op = hippoOps()[0]['op'] ?? '';
            $do($o);
            $sum = $o->sum();
            $shown = hippoOpState($GLOBALS['hippoPaths'])['ops'][0]['undo'];
            same("hippo op undo no: $what", [null, $no, [], $sum], [$was, $o->job('undo', $op)['no'] ?? null, $o->kinds(), $o->sum()]);
            $what === 'another disk is at its place' || same("hippo op undo no: $what: what the page says of it", $says, $shown);
        } finally {
            $o->close();
        }
    }
}

/** What a disk, a file system, the stick or a block doesn't say, or says wrongly: never taken for a yes */
function testHippoOpSilent(): void
{
    // a ZFS whose labels don't say how long it is: all of them, or the one that could say it is longer
    foreach (['none of its labels says' => [0, 1, 2, 3], 'one of its labels doesn\'t say' => [3]] as $what => $which) {
        $o = new HippoOpBench('hippo-op-silent', 'gpt');
        try {
            $size = hippoWhyImage('zfs')['size'];
            $all = intdiv($size, HIPPO_ZFS_LABEL);
            foreach ($which as $i) {
                $at = ($i < 2 ? $i : $all - 4 + $i) * HIPPO_ZFS_LABEL;
                $label = (string) file_get_contents($o->b->at['sdh1'][0], false, null, $o->b->at['sdh1'][1] + $at, HIPPO_ZFS_LABEL);
                $o->b->write('sdh1', $at, hippoWhyLabelAt(str_replace("\0\0\0\x05asize\0\0\0", "\0\0\0\x05asizf\0\0\0", $label), $at));
            }
            $o->accident('sdh', 'zero');
            $sum = $o->sum();
            same("hippo op silent: a ZFS, $what how long it is: no", ['long', [], $sum], [$o->operate('tank')['no'] ?? null, $o->kinds(), $o->sum()]);
        } finally {
            $o->close();
        }
    }

    $o = new HippoOpBench('hippo-op-silent', 'gpt');
    try {
        $ops = fn (): array => hippoOpState($GLOBALS['hippoPaths'])['ops'][0];
        $shell = $GLOBALS['hippoOpShell'];
        $after = fn (string $kind, callable $do): callable => function (string $block) use ($shell, $o, $kind, $do): string { $out = $shell($block); $o->kind($block) === $kind && $do(); return $out; };
        $o->accident('sdc', 'foreign');
        $ill = $o->sum();

        // the disk answers no more once it is written
        $GLOBALS['hippoOpShell'] = $after('write', function () use ($o): void { $o->b->say['sdc']['spot'] = [1, '']; });
        same('hippo op silent: written, and the disk answers no more: nobody knows what stands there: «half», and no way back', ['half', 'half', 'nothing'], [$o->operate('disk1')['no'] ?? null, $ops()['phase'], $ops()['undo']]);
        unset($o->b->say['sdc']['spot']);
        $GLOBALS['hippoOpShell'] = $shell;
        $o->accident('sdc', 'foreign');
        $running = null;
        $o->before['write'] = function () use (&$running): void { $running = hippoOpPublic($GLOBALS['hippoPaths'], [], true)[0]['broken']; };
        same('hippo op silent: while he writes nothing is «broken off»', [null, false], [$o->operate('disk1')['no'] ?? null, $running]);
        $o->before = [];
        $whole = $o->sum();

        // on the way back the disk says what happened, not the block
        $o->instead['undo'] = [['dd if=$START', 'dd if=$END', 'cmp '], ['true if=$START', 'true if=$END', 'true ']];
        same('hippo op silent: the way back says OK, and the disk is as it was: not «taken back», and not «nothing was tried»', ['undo_half', 'undo_half', $whole], [$o->job('undo', hippoOps()[0]['op'])['no'] ?? null, $ops()['phase'], $o->sum()]);
        $o->instead = [];
        $o->accident('sdc', 'foreign');
        $o->operate('disk1');
        $o->instead['undo'] = ['cmp -n', 'false -n'];
        same('hippo op silent: the way back says STOP, and all of it stands there: taken back', [null, 'undone', $ill], [$o->job('undo', hippoOps()[0]['op'])['no'] ?? null, $ops()['phase'], $o->sum()]);
        $o->instead = [];

        // ended in the middle of it: the disk is looked at all the same; and a look from before says nothing of it
        $o->operate('disk1');
        $then = (string) file_get_contents(hippoOpDir() . '/look.json');
        $GLOBALS['hippoOpShell'] = $after('undo', fn () => throw new RuntimeException('ended'));
        $no = $o->job('undo', hippoOps()[0]['op'])['no'] ?? null;
        $GLOBALS['hippoOpShell'] = $shell;
        same('hippo op silent: ended in the middle of the way back: the disk was looked at', ['failed', 'other'], [$no, $o->shown('disk1')['look']['state'] ?? null]);
        $x = json_decode($then, true);
        $x['disks']['MODEL_SERIAL-disk1']['at'] = hippoOps()[0]['at'];
        file_put_contents(hippoOpDir() . '/look.json', json_encode($x));
        same('hippo op silent: … and the look from before it, when all was well, doesn\'t make it «done»', ['undoing', true], [$ops()['phase'], $ops()['broken']]);

        // the first try broken off, its entry long gone from the log: its backup is still known by the second one
        $o->accident('sdh', 'zero');
        $o->before['write'] = function (HippoOpBench $o): void { $o->before = []; throw new RuntimeException('killed'); };
        $o->operate('tank');
        $first = hippoOps()[0];
        $o->operate('tank');
        $log = json_decode((string) file_get_contents(hippoOpLog()), true);
        file_put_contents(hippoOpLog(), json_encode(['ops' => array_values(array_filter($log['ops'], fn (array $y): bool => $y['op'] !== $first['op']))] + $log));
        same('hippo op silent: a backup that only the way back of a later operation leads to is no stray one', [true, []], [$ops()['files'] !== [] && in_array($first['saves']['start']['file'], $ops()['files'], true), hippoOpState($GLOBALS['hippoPaths'])['saves']]);

        // a healthy table over a file system that shows nothing: there is nothing to do, so nothing speaks against it
        $o->job('undo', $ops()['op']);
        $o->operate('tank');
        $o->b->write('sdh1', 0, str_repeat("\0", HIPPO_MIB));
        $o->b->write('sdh1', $size - HIPPO_MIB, str_repeat("\0", HIPPO_MIB));
        $o->job('look');
        same('hippo op silent: the table is in order, whatever is wrong inside', ['ok', null], [$o->shown('tank')['look']['state'], $o->shown('tank')['look']['no']]);

        // the kernel has the good partition, and one more that isn't in the table
        $o->operate('disk1');
        $parts = hippoOpRecord()['MODEL_SERIAL-disk1']['table']['parts'];
        $knows = hippoOpKnows('disk1', $GLOBALS['hippoPaths']);
        $o->b->kernel('sdc', [...$parts, [2, 1 << 20, 1 << 20]], (int) filesize($o->b->at['sdc'][0]));
        same('hippo op silent: the kernel works with one partition more than the table has: it doesn\'t know this table', [true, false], [$knows, hippoOpKnows('disk1', $GLOBALS['hippoPaths'])]);
        $o->kernel('sdc');

        // a partition the kernel gives no number for
        $o->accident('sdc', 'foreign');
        $k = hippoKernel('sdc', (string) $GLOBALS['hippoPaths']['block']);
        $held = hippoOpHeld($k, $GLOBALS['hippoPaths']);
        unlink("{$o->b->tmp}/lab/block/sdc/sdc1/dev");
        same('hippo op silent: a partition without its number: who has it open can\'t be asked, so somebody has', [null, 'open'], [$held, hippoOpHeld($k, $GLOBALS['hippoPaths'])]);
        $o->kernel('sdc');

        // the array starts as he begins to look: no further disk is asked
        $o->var['fsState'] = 'Starting';
        $o->again();
        $said = $o->job('look');
        $o->var['fsState'] = 'Stopped';
        $o->again();
        same('hippo op silent: the array starts as he begins to look: the round ends there', ['array', null], [$said['no'] ?? null, $o->shown('tank')['look']]);

        // a record that has no table of this disk, and why
        $d = ['twin' => false, 'place' => 'data', 'device' => 'sdc', 'id' => 'MODEL_SERIAL-disk1'];
        same('hippo op silent: he never saw it mounted · he never saw it at all', ['blind', 'none'], [hippoOpCant(['blind' => true], 'disk1', $d, $GLOBALS['hippoPaths']), hippoOpCant([], 'disk1', $d, $GLOBALS['hippoPaths'])]);

        // the log on the flash is broken: the copy of the whole one stays
        hippoOpTick();
        $copy = (string) file_get_contents(hippoOpLogCopy());
        file_put_contents(hippoOpLog(), substr($copy, 0, 40));
        touch(hippoOpLog(), time() + 5);
        hippoOpTick();
        same('hippo op silent: a broken log isn\'t copied over the whole one', [true, $copy], [str_contains($copy, '"ops"'), file_get_contents(hippoOpLogCopy())]);

        // the array runs, and a disk without a place says the same serial: said then already
        $o->up();
        $cant = fn (): ?string => hippoFileNow(hippoFile(), readCfg((string) $GLOBALS['hippoPaths']['disks_ini'], true), time(), (string) $GLOBALS['hippoPaths']['block'])['tank']['cant'];
        $alone = $cant();
        file_put_contents("{$o->b->tmp}/lab/devs.ini", "[\"dev1\"]\nname=\"dev1\"\nid=\"MODEL_SERIAL-tank\"\ndevice=\"sdx\"\nsectors=\"1000\"\nsector_size=\"512\"\n");
        same('hippo op silent: a second disk of that serial, without a place: with the array running as well nobody can say which one it is', ['unsure', true], [$cant(), $alone !== 'unsure']);
    } finally {
        $o->close();
    }

    // what another tool laid at the disk's very end lies in the partition, when that reaches so far: the good table doesn't bring it back, and he says so
    foreach (['to the disk\'s end' => true, 'not that far' => false] as $what => $full) {
        $o = new HippoOpBench('hippo-op-silent', 'mbr', full: $full);
        try {
            $o->accident('sdc', 'foreign');
            same("hippo op silent: a foreign GPT, and the partition reaches $what", [null, $full], [$o->operate('disk1')['no'] ?? null, hippoOpState($GLOBALS['hippoPaths'])['ops'][0]['tail'] ?? null]);
        } finally {
            $o->close();
        }
    }

    // beside an MBR there is one backup alone, and its name is taken
    $o = new HippoOpBench('hippo-op-silent');
    try {
        $o->accident('sdc', 'zero');
        $sum = $o->sum();
        file_put_contents("{$o->b->tmp}/cmds/date", "#!/bin/bash\necho 20270101-130000\n");
        file_put_contents($mine = "{$o->room}/boot/" . hippoSheetName(hippoOpRecord()['MODEL_SERIAL-disk1']) . '-20270101-130000-start.img', 'mine');
        same('hippo op silent: a backup of the disk\'s beginning is never written over', ['save', 'mine', $sum], [$o->operate('disk1')['no'] ?? null, file_get_contents($mine), $o->sum()]);

        // a partition's name is anybody's text, and may read like a place: the place it is at counts
        $e = hippoOpRecord()['MODEL_SERIAL-disk1'];
        $len = intdiv(hippoWhyImage('xfs')['size'], 512);
        $size = (int) filesize($o->b->at['sdc'][0]);
        [$at, $ext] = hippoMade('ext4');
        [, $luks, , , $uuid] = hippoMade('luks2');
        foreach (['another file system in a partition' => [2048, 400000, 'start= 900000, size= 8', $e, 2048 * 512 + $at, $ext], 'an encrypted one made longer' => [64, $len + 2048, 'start= 64, size= 8', ['luks' => true, 'uuid' => $uuid] + $e, 32768, $luks]] as $what => [$first, $n, $name, $entry, $to, $bytes]) {
            foreach (['files' => false, $name => true] as $called => $odd) {
                $ends = hippoMakeGpt([[$first, $first + $n - 1, $called]], $size, 512, 'tool');
                $o->b->write('sdc', $to, $bytes);
                $o->b->write('sdc', 0, substr($ends[0], 0, 17408));
                $o->b->write('sdc', $size - 33 * 512, substr($ends[1], -33 * 512));
                $blocks = array_column(hippoSheet($entry), 1, 0);
                $GLOBALS['hippoOpShell']($blocks['table']);
                $sum = $o->sum();
                $says = explode("\n", rtrim($GLOBALS['hippoOpShell']($blocks['write'])));
                same("hippo op silent: $what" . ($odd ? ', and its name reads like another place' : '') . ': STOP, and nothing is written', ['STOP', $sum], [end($says), $o->sum()]);
            }
        }

        $o->accident('sdh', 'zero');
        $blocks = array_column(hippoSheet(hippoOpRecord()['MODEL_SERIAL-tank']), 1, 0);
        unlink("{$o->b->tmp}/cmds/zdb");
        $shell = $GLOBALS['hippoOpShell'];          // a server without zdb: the sheet's block can't ask a ZFS how long it is
        $shell($blocks['table']);
        $sum = $o->sum();
        $says = explode("\n", rtrim($shell($blocks['write'])));
        same('hippo op silent: no zdb: STOP, and nothing is written', ['STOP', $sum], [end($says), $o->sum()]);
    } finally {
        $o->close();
    }
}

/** The night shift's part: what the page sees, and that only a wish in exactly its shape becomes a job */
function testHippoOpNight(): void
{
    $o = new HippoOpBench('hippo-op-night');
    try {
        $o->accident('sdc', 'zero');
        $began = [];
        $go = function (array $args) use (&$began): void { $began[] = $args; };
        same('hippo op night: with a disk file on the flash the night shift stays on for him, and his page has its state', [true, 'Stopped', true, ['disk1', 'tank'], null], [hippoOpNight(1, $go), ($s = hippoOpKept('state'))['array'], $s['stopped'], array_column($s['disks'], 'name'), $s['job']]);
        $file = hippoOpDir() . '/state.json';
        same('hippo op night: … root\'s alone', ['0700', '0600'], [substr(sprintf('%o', fileperms(hippoOpDir())), -4), substr(sprintf('%o', fileperms($file)), -4)]);
        $seen = str_repeat('a', 64);
        $ask = function (array $x, int $age = 0) use ($go, &$began): array { $began = []; hippoOpKeep('ask', $x + ['v' => 1, 'at' => time() - $age]); hippoOpNight(2, $go); hippoOpKeep('step', null); return [$began, hippoOpKept('ask')]; };
        same('hippo op night: a wish becomes his job, once, and is taken away', [[['look']], []], $ask(['do' => 'look']));
        same('hippo op night: … to write', [[['write', 'disk1', 'MODEL_SERIAL-disk1', $seen]], []], $ask(['do' => 'write', 'disk' => 'disk1', 'id' => 'MODEL_SERIAL-disk1', 'seen' => $seen]));
        same('hippo op night: … to take back', [[['undo', '20270101-120000-abcd']], []], $ask(['do' => 'undo', 'op' => '20270101-120000-abcd']));
        foreach (['an old one' => [['do' => 'look'], HIPPO_OP_ASK + 5], 'from the future' => [['do' => 'look'], -HIPPO_OP_ASK - 5], 'another word' => [['do' => 'format']], 'no serial' => [['do' => 'write', 'disk' => 'disk1', 'seen' => $seen]],
                  'a path for a place' => [['do' => 'write', 'disk' => '../x', 'id' => 'a', 'seen' => $seen]], 'a list for a serial' => [['do' => 'write', 'disk' => 'disk1', 'id' => ['a'], 'seen' => $seen]], 'nothing seen' => [['do' => 'write', 'disk' => 'disk1', 'id' => 'a', 'seen' => '']],
                  'an operation with a path' => [['do' => 'undo', 'op' => '../../x']], 'an option' => [['do' => 'undo', 'op' => "-x\n"]]] as $what => $x) {
            same("hippo op night: no job from $what", [[], []], $ask(...$x));
        }
        $lock = fopen(hippoOpDir() . '/lock', 'ce');
        flock($lock, LOCK_EX);
        same('hippo op night: while one of his works none begins', [[], []], $ask(['do' => 'look']));
        fclose($lock);

        // the page's side: a PHP of its own, as the web server's is
        $run = dirname(hippoOpDir()) . '/web';
        mkdir("$run/hippocrash-op", 0700, true);
        file_put_contents("$run/web.php", '<?php require ' . var_export(OFFICE_DIR . '/src/bootstrap.php', true) . '; require_once ' . var_export(OFFICE_DIR . '/src/hippocrash-stopped.php', true) . '; $run = ' . var_export($run, true) . ';' . <<<'PHP'
            $put = fn (array $x) => file_put_contents("$run/hippocrash-op/state.json", json_encode($x));
            $agent = ['running' => false, 'no_data' => ['array' => 'Stopped', 'dir' => '/x']];
            $left = function (string $action, array $data) use ($agent, $run): array { $r = officeHippoStoppedAsk($action, $data, $agent, $run, 0.3); return [$r['ok'], $r['error']['key'] ?? null, glob("$run/hippocrash-op/{,.}*{ask,tmp}*", GLOB_BRACE) ?: []]; };
            $put(['time' => time(), 'disks' => [], 'job' => null]);
            $out['fresh'] = [officeHippoStopped($agent, $run) !== null, officeHippoStopped($agent, $run, time() + 60) !== null, officeHippoStopped(['running' => true] + $agent, $run) !== null, officeHippoStopped(['no_data' => ['array' => 'Started']] + $agent, $run) !== null];
            $out['page'] = array_intersect_key(officeHippoStoppedState($agent, $run)['state'], ['stopped' => 1, 'op' => 1])['stopped'] ?? null;
            $out['nobody'] = $left('hippocrash.op_look', []);
            $out['bad'] = [$left('hippocrash.op_write', ['disk' => 'disk1'])[1], $left('hippocrash.op_undo', ['op' => ['x']])[1]];
            $out['runs'] = officeHippoStoppedAsk('hippocrash.op_look', [], ['running' => true], $run, 0.1)['error']['key'];
            $put(['time' => time(), 'disks' => [], 'job' => ['do' => 'look']]);
            $out['busy'] = $left('hippocrash.op_look', [])[1];
            $put(['time' => time(), 'disks' => [], 'job' => null]);
            // from here on somebody takes whatever is left there, so only his own look at the folder can keep a wish back
            $taken = function (callable $do) use ($run): array {
                $p = proc_open(['/bin/sh', '-c', 'i=0; while [ $i -lt 200 ]; do i=$((i+1)); [ -e "$1" ] && rm -f "$1" && echo taken && exit; sleep 0.01; done', 'sh', "$run/hippocrash-op/ask.json"], [1 => ['pipe', 'w']], $io);
                $r = $do();
                proc_terminate($p);
                return [...$r, trim((string) stream_get_contents($io[1]))];
            };
            $ask = fn (): array => $left('hippocrash.op_look', []);
            $out['mine'] = $taken($ask);
            chmod("$run/hippocrash-op", 0755);
            $out['open'] = $taken($ask);
            chmod("$run/hippocrash-op", 0700);
            $out['root'] = chown("$run/hippocrash-op", 99);
            $out['theirs'] = $taken($ask);
            echo json_encode($out);
            PHP);
        $web = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$run/web.php")), true) ?? [];
        same('hippo op page: the state counts while it is fresh, the array isn\'t started and the agent is away', [[true, false, false, false], true], [$web['fresh'] ?? null, $web['page'] ?? null]);
        same('hippo op page: nobody takes the wish: it is taken away again, and said', [false, 'op_nobody', []], $web['nobody'] ?? null);
        same('hippo op page: a wish without its words isn\'t left at all', ['bad_request', 'bad_request'], $web['bad'] ?? null);
        same('hippo op page: he works already; the array is started', ['op_busy', 'op_array'], [$web['busy'] ?? null, $web['runs'] ?? null]);
        same('hippo op page: somebody takes the wish: heard', [true, null, [], 'taken'], $web['mine'] ?? null);
        same('hippo op page: into a folder others could look into nothing goes, though somebody would take it', [false, 'op_nobody', [], ''], $web['open'] ?? null);
        same('hippo op page: … nor into one that is somebody else\'s', [true, [false, 'op_nobody', [], '']], [$web['root'] ?? null, $web['theirs'] ?? null]);

        // the array runs again: the log goes to where the office keeps its things, and his page shows it
        $o->operate('disk1');
        hippoOpTick();
        same('hippo op tick: the log in the data folder is the flash\'s', [true, 1], [file_get_contents(hippoOpLog()) === file_get_contents(hippoOpLogCopy()), count(json_decode((string) file_get_contents(hippoOpLogCopy()), true)['ops'])]);
        $o->var['fsState'] = 'Started';
        $o->again();
        same('hippo op page: with the array running: what was done, and that it can\'t be taken back any more', [['disk1', 'ok', 'started']], array_map(fn (array $x): array => [$x['name'], $x['phase'], $x['undo']], hippoOpPage($GLOBALS['hippoPaths'], [])['ops']));

        // let go: no disk file on the flash any more
        unlink(hippoFlashFile());
        same('hippo op night: no disk file, nobody hired: he keeps nobody awake, and his page is gone', [false, false], [hippoOpNight(9, $go), is_file($file)]);
    } finally {
        $o->close();
    }
}

/** The code itself: what the operating table can do to a disk is the sheet's four blocks and the way back from them, and nothing else in the office starts either */
function testHippoOpCode(): void
{
    $op = php_strip_whitespace(OFFICE_DIR . '/agent/desks/hippocrash-op.php');
    $calls = function (string $code): array {
        preg_match_all('/(?<![\w$>])(run|runAll|exec|shell_exec|system|passthru|popen|proc_open|hostLaunch|hostRun|pcntl_exec)\((\[[^,\]]{0,60}(?:, [^,\]]{0,60}){0,1}|[^;]{0,20})/', $code, $m, PREG_SET_ORDER);
        $l = array_values(array_unique(array_map(fn (array $x): string => "$x[1]($x[2]", $m)));
        sort($l);
        return $l;
    };
    same('hippo op code: every command he starts', ["proc_open(['setsid', '-f'", "run(\$c, 60, 4 * HIPPO_MI", "run(['blockdev', '--rereadpt'", "run(['env', '-i'", "run([(string) (\$paths['zpool'"], $calls($op));
    same('hippo op code: … and what reads the flash back reads alone', ["\$run(['sync', '-f', \$file])", "\$run(['sync', \$file, dirname(\$file)])", "\$run(['dd', \"if=\$file\", 'bs=1M', 'iflag=direct', 'status=none'])", "\$run(['dd', \"if=\$file\", 'bs=1M', 'status=none'])"], preg_match_all('/\$run\(.*?\]\)/', $op, $m) ? $m[0] : []);
    $body = fn (string $name, string $code): string => preg_match('/function ' . $name . '\(.*?(?=\bfunction hippo|$)/s', $code, $m) ? $m[0] : '';
    same('hippo op code: a disk is written to in the way back alone: both ends, by its serial', [3, 2, 1], [substr_count($op, 'of='), substr_count($body('hippoOpBack', $op), 'of=$DISK bs=64K'), substr_count($body('hippoOpGuarded', $op), "'dd if=\$GOOD-start of=\$DISK '")]);        // (the third is the place hippoOpGuarded() looks for)
    same('hippo op code: … no file system is made, no mark wiped, no partition tool writes', 0, preg_match('/mkfs|wipefs|sfdisk|sgdisk|parted|cryptsetup|blkdiscard|hdparm|zpool\', \'(?!status)|mdcmd|emcmd/', $op));
    preg_match_all('/(?<!function )hippoOpBlock\(([^)]*\]?)/', $op, $m);
    same('hippo op code: the blocks he runs: the sheet\'s four, in their order, and the way back', ['$blocks[\'table\']', '$blocks[\'save\']', 'hippoOpGuarded($blocks[\'write\'], $paths', '$blocks[\'look\']', 'hippoOpBack($e, $op[\'back\'], $paths'], $m[1]);
    same('hippo op code: … and those four are hippoSheet()\'s, untouched', 1, substr_count($op, '$blocks = array_column(hippoSheet($e), 1, 0);'));
    $w = $body('hippoOpWrite', $op);
    $order = array_map(fn (string $x): int => (int) strpos($w, $x), ["\$blocks['save']", 'hippoOpSaves($saved', 'hippoOpNote($op)', '[$e2, $d2, $var, $k] = hippoOpNow(', 'hippoOpNo($e2', 'hippoOpQuiet($k', 'hippoOpEnds($k)', "hippoOpStopped(readCfg(", "\$blocks['write']"]);
    $sorted = $order;
    sort($sorted);
    same('hippo op code: saved, read back, noted down, asked once more, and only then written', [$sorted, false], [$order, in_array(0, $order, true)]);
    $others = [];
    foreach (['agent', 'src', 'plugin'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OFFICE_DIR . "/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php' && $f->getFilename() !== 'hippocrash-op.php' && preg_match('/hippoOp(?:Block|Back|Write|Undo|Start)\b/', php_strip_whitespace($f->getPathname()))) {
                $others[] = $f->getFilename();
            }
        }
    }
    same('hippo op code: nobody else starts any of it', [], $others);
    same('hippo op code: his job is one without the data folder, and it is no job anybody could start with the array running', [true, true], [isset(desks()['hippocrash']['ram_jobs'][HIPPO_OP_JOB]), !isset(desks()['hippocrash']['jobs'][HIPPO_OP_JOB])]);
    same('hippo op code: with the array running the agent takes no order for it', [], array_values(array_filter(array_keys(desks()['hippocrash']['actions'] ?? []), fn (string $a): bool => str_starts_with($a, 'op_'))));
}

/** The states the page is drawn from in the click test and the pictures (tools/hippocrash/demo-op.mjs): the agent's own shape, nothing more and nothing less */
function testHippoOpDemo(): void
{
    $o = new HippoOpBench('hippo-op-demo', 'gpt');
    try {
        $o->accident('sdc', 'zero');
        $o->operate('disk1');
        $mine = hippoOpState($GLOBALS['hippoPaths']);
        $keys = function (array $a): array { $k = array_keys($a); sort($k); return $k; };
        $shape = fn (array $s): array => [$keys($s), $keys($s['disks'][0]), ...array_values(array_unique(array_map(fn (array $d): string => implode(' ', $keys($d['look'])), array_filter($s['disks'], fn (array $d): bool => ($d['look']['state'] ?? null) !== null)))), array_diff($keys($s['ops'][0] ?? []), $keys($GLOBALS['hippoOpMine']['ops'][0]))];
        $GLOBALS['hippoOpMine'] = $mine;
        $files = glob(OFFICE_DIR . '/tests/ui/demo/hippocrash-op-*.json') ?: [];
        $odd = [];
        foreach ($files as $f) {
            $x = json_decode((string) file_get_contents($f), true);
            $s = $x['op'];
            if (empty($x['stopped'])) {
                $odd = [...$odd, ...($keys($s) === ['auto', 'away', 'ops', 'saves'] && $keys($s['ops'][0]) === $keys($mine['ops'][0]) ? [] : [basename($f)])];
                continue;
            }
            $want = $shape($mine);
            $has = $shape($s);
            $s['at'] === null ? [$want[2], $has[2], $want[3], $has[3]] = [null, null, null, null] : null;
            $has === $want || $odd[] = basename($f) . ' ' . json_encode([$want, $has]);
        }
        same('hippo op demo: what the pictures are drawn from has the shape of what the night shift keeps', [true, []], [count($files) > 7, $odd]);
    } finally {
        unset($GLOBALS['hippoOpMine']);
        $o->close();
    }
}
