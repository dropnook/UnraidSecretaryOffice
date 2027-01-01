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

    public function __construct(string $name, string $label = 'mbr', array $over = [], ?callable $running = null)
    {
        $this->b = $b = new HippoBench(hardeningTmp($name));
        foreach (['hippoOpDir', 'hippoOpLog', 'hippoOpLogCopy', 'hippoOpShell', 'hippoOpTell', 'hippoOpNext', 'hippoOpCopied', 'hippoOpPause'] as $k) {
            $this->kept[$k] = $GLOBALS[$k] ?? null;
        }
        $t = $b->tmp;
        $this->room = "$t/room";
        foreach (['room/boot', 'room/tmp', 'proc/self', 'sys/module', 'ram'] as $d) {
            mkdir("$t/$d", 0700, true);
        }
        [$GLOBALS['hippoOpDir'], $GLOBALS['hippoOpLog'], $GLOBALS['hippoOpLogCopy'], $GLOBALS['hippoOpNext'], $GLOBALS['hippoOpCopied']] = ["$t/ram/op", "$t/flash/ops.json", "$t/ops-copy.json", null, null];
        $GLOBALS['hippoOpPause'] = 1000;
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
        $size = $first * 512 + $x['size'] + 2 * HIPPO_MIB - $first * 512 % HIPPO_MIB;
        $ends = $label === 'mbr' ? hippoMakeMbr($first, intdiv($x['size'], 512), substr(md5($dev), 0, 4)) : hippoMakeGpt([[$first, $first + intdiv($x['size'], 512) - 1]], $size, 512, $dev);
        $this->b->disk($dev, $ends, [[1, $first * 512, $x['size']]], $byid, $size);
        $md > 0 && $this->b->md($md, $dev, $first * 512, $x['size']);
        $this->b->write("{$dev}1", 0, $x['start']);
        $this->b->write("{$dev}1", $x['size'] - strlen($x['end']), $x['end']);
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

    public function stop(): void
    {
        $t = $this->b->tmp;
        exec('rm -rf ' . escapeshellarg("$t/lab/block") . '/md*');
        foreach (['sdc', 'sdh'] as $d) {
            $this->kernel($d);
        }
        $this->again();
        file_put_contents("$t/mdstat", "sbName=/boot/config/super.dat\nmdState=STOPPED\n");
        file_put_contents("$t/proc/swaps", "Filename\t\t\t\tType\t\tSize\t\tUsed\t\tPriority\n");
        file_put_contents("$t/proc/self/mountinfo", "22 1 0:2 / / rw shared:1 - rootfs rootfs rw\n");
        file_put_contents("$t/op-zpool", "#!/bin/bash\necho 'no pools available'\n");
        chmod("$t/op-zpool", 0700);
        $GLOBALS['hippoPaths'] = ['mdstat' => "$t/mdstat", 'sys' => "$t/sys", 'proc' => "$t/proc", 'boot' => "{$this->room}/boot", 'tmp' => "{$this->room}/tmp", 'zpool' => "$t/op-zpool"] + $this->b->paths();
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
        $gpt = fn (): array => hippoMakeGpt([[2048, intdiv($size, 512) - 4096]], $size, 512, 'somebody');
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
                    same("$at, $what: with the sheet's four blocks, word for word, in their order", $blocks, array_column($o->ran, 1));
                    // what a foreign GPT left behind an MBR's partition is nobody's: it stays, and it is no table without its front
                    $now = $o->sum();
                    $size = (int) filesize($o->b->at[$d][0]);
                    $label === 'mbr' && $what === 'foreign' ? $o->b->write($d, $size - 33 * 512, str_repeat("\0", 33 * 512)) : null;
                    same("$at, $what: the disk is byte for byte what it was before the accident, and no other was touched", $whole, $o->sum());
                    $label === 'mbr' && $what === 'foreign' ? $o->b->write($d, $size - 33 * 512, substr(hippoMakeGpt([[2048, intdiv($size, 512) - 4096]], $size, 512, 'somebody')[1], -33 * 512)) : null;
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
        'the driver says it runs, Unraid\'s file is old' => ['array', fn ($o) => file_put_contents("{$o->b->tmp}/mdstat", "mdState=STARTED\n")],
        'the driver can\'t be asked' => ['array', fn ($o) => unlink("{$o->b->tmp}/mdstat")],
        'one of the array\'s own devices is there' => ['array', fn ($o) => mkdir("{$o->b->tmp}/lab/block/md1p1")],
        'another disk in its place' => ['none', fn ($o) => $ini($o, ['disk1' => ['id' => 'MODEL_OTHER', 'idSb' => 'MODEL_OTHER']]), 'MODEL_OTHER'],
        'another disk in its place, the page still showed the old one' => ['changed', fn ($o) => $ini($o, ['disk1' => ['id' => 'MODEL_OTHER', 'idSb' => 'MODEL_OTHER']])],
        'its name by serial leads to another disk' => ['unsure', function ($o) { unlink("{$o->b->tmp}/byid/ata-MODEL_SERIAL-disk1"); symlink('../../sdh', "{$o->b->tmp}/byid/ata-MODEL_SERIAL-disk1"); }],
        'two disks say the same serial' => ['unsure', fn ($o) => $ini($o, ['tank' => ['id' => 'MODEL_SERIAL-disk1']])],
        'another size' => ['size', fn ($o) => file_put_contents($sdc($o) . '/size', '1230000')],
        'another sector size' => ['size', fn ($o) => file_put_contents($sdc($o) . '/queue/logical_block_size', '4096')],
        'read errors' => ['errors', fn ($o) => $ini($o, ['disk1' => ['numErrors' => '3']])],
        'Unraid has disabled it' => ['errors', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_DSBL']])],
        'Unraid calls it wrong, and it isn\'t the disk that belongs there' => ['errors', fn ($o) => $ini($o, ['disk1' => ['status' => 'DISK_WRONG', 'idSb' => 'MODEL_ELSE']])],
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
        'a self-test runs on it' => ['test', fn ($o) => $o->b->say['sdc']['about'] = [0, (string) json_encode(['ata_smart_data' => ['self_test' => ['status' => ['value' => 249]]]])]],
        'it can\'t be read' => ['unread', fn ($o) => $o->b->say['sdc']['spot'] = [1, '']],
        'its end can\'t be read whole' => ['unread', fn ($o) => $o->b->say['sdc']['start'] = [0, 'short']],
        'formatted anew, with the same layout' => ['proof', fn ($o) => $o->b->write('sdc', 32768, substr(hippoWhyImage('xfs-v4')['start'], 0, 65536))],
        'formatted anew, as something else' => ['proof', function ($o) { $x = hippoWhyImage('zfs'); $o->b->write('sdc', 32768, str_repeat("\0", HIPPO_MIB)); $o->b->write('sdc', 32768, $x['start']); $o->b->write('sdc', 32768 + $x['size'] - strlen($x['end']), $x['end']); }],
        'its file system isn\'t where the table says' => ['proof', fn ($o) => $o->b->write('sdc', 32768, str_repeat("\0", HIPPO_MIB))],
        'a second file system stands at the very beginning of the disk' => ['block', fn ($o) => $o->b->write('sdc', 1024, hippoMade('ext4')[1])],
        'the stick is full' => ['room', fn ($o) => $GLOBALS['hippoPaths']['boot'] = "{$o->b->tmp}/nowhere"],
        'the backup isn\'t what stands on the disk' => ['save', fn ($o) => $o->instead['save'] = ['$DISK > $SAVE-start.img', '$DISK | tr "\\000" x > $SAVE-start.img']],
        'the backup can\'t be written' => ['save', fn ($o) => $o->instead['save'] = ['> $SAVE-start.img', '> /nowhere-$SAVE/x']],
        'the log can\'t be written' => ['failed', function ($o) { mkdir("{$o->b->tmp}/flash/x"); $GLOBALS['hippoOpLog'] = "{$o->b->tmp}/flash/none/ops.json"; }],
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
            if (!in_array($no, ['changed', 'block', 'room', 'save', 'failed', 'table'], true)) {
                same("hippo op no: $what: the page says it too, before any click", $no, $shown['no'] ?? $shown['look']['no'] ?? null);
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
        'the driver starts' => ['array', fn (HippoOpBench $o) => file_put_contents("{$o->b->tmp}/mdstat", "mdState=STARTED\n")],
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
        same('hippo op broken: … looked at again: only the end is missing, and nothing speaks against going on', ['end', null, null], [$o->shown('tank')['look']['state'], $o->shown('tank')['look']['no'], $o->shown('tank')['no']]);
        $mine = glob("{$o->room}/boot/*");
        $sums = array_map('md5_file', $mine);
        $said = $o->operate('tank');
        $op = hippoOps()[0];
        same('hippo op broken: … done again: the disk is whole, and every backup from before is still there as it was', [null, 'ok', $whole, $sums], [$said['no'] ?? null, $op['phase'], $o->sum(), array_map('md5_file', $mine)]);
        check('hippo op broken: … the page names both backups', count(array_unique(hippoOpState($GLOBALS['hippoPaths'])['ops'][0]['files'])) === 4);
        same('hippo op broken: … taken back: what stood there before he ever began, not the half in between', [null, $ill], [$o->job('undo', $op['op'])['no'] ?? null, $o->sum()]);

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
        $sum = $o->sum();
        same('hippo op broken: a backup is never written over: no name for it, no operation', [null, 'save', $md5, $sum], [$one, $o->operate('tank')['no'] ?? null, md5_file($file), $o->sum()]);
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
            chmod("$run/hippocrash-op", 0755);
            $out['open'] = $left('hippocrash.op_look', []);
            echo json_encode($out);
            PHP);
        $web = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$run/web.php")), true) ?? [];
        same('hippo op page: the state counts while it is fresh, the array isn\'t started and the agent is away', [[true, false, false, false], true], [$web['fresh'] ?? null, $web['page'] ?? null]);
        same('hippo op page: nobody takes the wish: it is taken away again, and said', [false, 'op_nobody', []], $web['nobody'] ?? null);
        same('hippo op page: a wish without its words isn\'t left at all', ['bad_request', 'bad_request'], $web['bad'] ?? null);
        same('hippo op page: he works already; the array is started', ['op_busy', 'op_array'], [$web['busy'] ?? null, $web['runs'] ?? null]);
        same('hippo op page: into a folder others could look into nothing goes', [false, 'op_nobody', []], $web['open'] ?? null);

        // the array runs again: the log goes to where the office keeps its things, and his page shows it
        $o->operate('disk1');
        hippoOpTick();
        same('hippo op tick: the log in the data folder is the flash\'s', [true, 1], [file_get_contents(hippoOpLog()) === file_get_contents(hippoOpLogCopy()), count(json_decode((string) file_get_contents(hippoOpLogCopy()), true)['ops'])]);
        $o->var['fsState'] = 'Started';
        $o->again();
        same('hippo op page: with the array running: what was done, and that it can\'t be taken back any more', [['disk1', 'ok', 'started']], array_map(fn (array $x): array => [$x['name'], $x['phase'], $x['undo']], hippoOpPage($GLOBALS['hippoPaths'])['ops']));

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
    same('hippo op code: every command he starts', ["proc_open(['setsid', '-f'", "run(['blockdev', '--rereadpt'", "run(['dd', \"if=\$file\"", "run(['env', '-i'", "run(['sync', '-f'", "run([(string) (\$paths['zpool'"], $calls($op));
    $body = fn (string $name, string $code): string => preg_match('/function ' . $name . '\(.*?(?=\bfunction hippo|$)/s', $code, $m) ? $m[0] : '';
    same('hippo op code: a disk is written to in the way back alone: both ends, by its serial', [2, 2], [substr_count($op, 'of='), substr_count($body('hippoOpBack', $op), 'of=$DISK bs=64K')]);
    same('hippo op code: … no file system is made, no mark wiped, no partition tool writes', 0, preg_match('/mkfs|wipefs|sfdisk|sgdisk|parted|cryptsetup|blkdiscard|hdparm|zpool\', \'(?!status)|mdcmd|emcmd/', $op));
    preg_match_all('/(?<!function )hippoOpBlock\(([^)]*\]?)/', $op, $m);
    same('hippo op code: the blocks he runs: the sheet\'s four, in their order, and the way back', ['$blocks[\'table\']', '$blocks[\'save\']', '$blocks[\'write\']', '$blocks[\'look\']', 'hippoOpBack($e, $op[\'back\']'], $m[1]);
    same('hippo op code: … and those four are hippoSheet()\'s, untouched', 1, substr_count($op, '$blocks = array_column(hippoSheet($e), 1, 0);'));
    $w = $body('hippoOpWrite', $op);
    $order = array_map(fn (string $x): int => (int) strpos($w, $x), ["\$blocks['save']", 'hippoOpSaves($saved', 'hippoOpNote([', '[$e2, $d2, $var, $k] = hippoOpNow(', 'hippoOpNo($e2', 'hippoOpQuiet($k', 'hippoOpEnds($k)', "hippoOpStopped(readCfg(", "\$blocks['write']"]);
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
                $odd = [...$odd, ...($keys($s) === ['ops'] && $keys($s['ops'][0]) === $keys($mine['ops'][0]) ? [] : [basename($f)])];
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
