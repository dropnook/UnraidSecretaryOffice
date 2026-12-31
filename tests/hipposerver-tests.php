<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash: the server itself (agent/desks/hippocrash-server.php). HippoServerLab writes a made-up server as the kernel and the BIOS show a real one: the shape of its files is that of a real
 * board (Z890, two NVMe in slots slower than they are, three controllers of six disks, a graphics card a VM uses; 2026-12-31), the names are not.
 */

final class HippoServerLab
{
    public function __construct(public string $dir)
    {
        foreach (['dmi', 'pci', 'cpus/cpu0', 'hwmon', 'block'] as $d) {
            @mkdir("$dir/$d", 0700, true);
        }
        file_put_contents("$dir/pci.ids", "# a list like Unraid's\n8086  Intel Corporation\n\t125c  Ethernet Controller I226-V\n\t7f62  800 Series Chipset Family SATA Controller (AHCI)\n\t\t1458 b005  A board's own line\n"
            . "10de  NVIDIA Corporation\n\t2c05  GB203 [GeForce RTX 5070 Ti]\n1b21  ASMedia Technology Inc.\n\t1166  ASM1166 Serial ATA Controller\n144d  Samsung Electronics Co Ltd\n\ta810  NVMe SSD 9100 PRO [PM9E1]\n"
            . "1def  Example Corporation\n\t0001  SAS3008 PCI-Express Fusion-MPT SAS-3\n\t0002  10-Gigabit X540-AT2\n\t0003  EX10 [Example Graphics 60]\nC 01  Mass storage controller\n");
    }

    public function paths(): array
    {
        $d = $this->dir;
        return ['dmi' => "$d/dmi", 'pci' => "$d/pci", 'pci_ids' => "$d/pci.ids", 'cpuinfo' => "$d/cpuinfo", 'cpus' => "$d/cpus", 'hwmon' => "$d/hwmon", 'meminfo' => "$d/meminfo", 'uptime' => "$d/uptime",
            'memtest' => "$d/memtest", 'dmidecode' => "$d/dmidecode", 'block' => "$d/block"];
    }

    /** @param array<string, string|int> $files */
    public function files(string $in, array $files): void
    {
        @mkdir("{$this->dir}/$in", 0700, true);
        foreach ($files as $name => $text) {
            @mkdir(dirname("{$this->dir}/$in/$name"), 0700, true);
            file_put_contents("{$this->dir}/$in/$name", "$text\n");
        }
    }

    public function board(string $maker = 'Example Technology Co., Ltd.', string $name = 'X570 HOME', string $bios = 'F21', string $date = '06/11/2026', ?int $battery = 3168): void
    {
        $this->files('dmi', ['board_vendor' => $maker, 'board_name' => $name, 'bios_version' => $bios, 'bios_date' => $date]);
        $this->files('hwmon/hwmon4', ['name' => 'it8696', 'in0_label' => 'Vcore', 'in0_input' => '900'] + ($battery === null ? [] : ['in8_label' => 'Vbat', 'in8_input' => $battery]));
    }

    /** $braked: [how often, ms], null: a CPU that doesn't count it */
    public function cpu(string $name, int $cores, int $threads, ?array $temp = [61000, 85000, 105000], ?array $braked = [0, 0], string $flags = 'fpu', int $up = 831755, string $driver = 'coretemp'): void
    {
        $text = '';
        for ($i = 0; $i < $threads; $i++) {
            $text .= "processor\t: $i\nvendor_id\t: GenuineIntel\nmodel name\t: $name\nphysical id\t: 0\ncore id\t\t: " . $i % $cores . "\nflags\t\t: $flags\n\n";
        }
        file_put_contents("{$this->dir}/cpuinfo", $text);
        file_put_contents("{$this->dir}/uptime", "$up.53 99.0\n");
        exec('rm -rf ' . escapeshellarg("{$this->dir}/hwmon/hwmon2") . ' ' . escapeshellarg("{$this->dir}/cpus/cpu0/thermal_throttle"));
        if ($temp !== null) {
            $this->files('hwmon/hwmon2', ['name' => $driver, 'temp1_input' => $temp[0]] + (isset($temp[1]) ? ['temp1_max' => $temp[1]] : []) + (isset($temp[2]) ? ['temp1_crit' => $temp[2]] : []));
        }
        if ($braked !== null) {
            $this->files('cpus/cpu0/thermal_throttle', ['core_throttle_count' => 0, 'core_throttle_total_time_ms' => 0, 'package_throttle_count' => $braked[0], 'package_throttle_total_time_ms' => $braked[1]]);
        }
    }

    /** $modules: a size in GB a slot, 0: empty */
    public function ram(array $modules, string $type = 'DDR5', int $can = 6400, int $speed = 6400, string $ecc = 'None', bool $test = true): void
    {
        file_put_contents("{$this->dir}/meminfo", 'MemTotal:       ' . (int) (array_sum($modules) * 1048576 * 0.98) . " kB\nMemFree: 1 kB\n");
        $text = "Physical Memory Array\n\tLocation: System Board Or Motherboard\n\tUse: System Memory\n\tError Correction Type: $ecc\n\tMaximum Capacity: 128 GB\n\tNumber Of Devices: " . count($modules) . "\n\n";
        foreach ($modules as $gb) {
            $text .= $gb ? "Memory Device\n\tTotal Width: 64 bits\n\tSize: $gb GB\n\tForm Factor: DIMM\n\tType: $type\n\tSpeed: $can MT/s\n\tManufacturer: Example\n\tConfigured Memory Speed: $speed MT/s\n\n"
                : "Memory Device\n\tTotal Width: Unknown\n\tSize: No Module Installed\n\tType: Unknown\n\n";
        }
        file_put_contents("{$this->dir}/dmidecode", "#!/bin/sh\necho \"\$@\" >> {$this->dir}/asked\ncat <<'EOF'\n{$text}EOF\n");
        chmod("{$this->dir}/dmidecode", 0755);
        $test ? touch("{$this->dir}/memtest") : @unlink("{$this->dir}/memtest");
    }

    /**
     * A card. $way: the devices above it from the CPU down, each address => its most [GT/s, lanes]; [] = built in. $max, $now: its own link, null: the kernel knows none.
     * $disks: the devices on it · $more: files besides (power/runtime_status, nvme/nvme0/model)
     */
    public function card(string $id, string $class, string $vendor, string $device, array $way, ?array $max, ?array $now, array $disks = [], array $more = []): void
    {
        $say = fn (?array $l): array => $l === null ? ['Unknown', 0] : [($l[0] === 2 ? '2.5' : "$l[0].0") . ' GT/s PCIe', $l[1]];
        $at = 'devices/pci0000:00';
        foreach ($way as $port => $l) {
            $at .= "/$port";
            $this->files($at, ['class' => '0x060400', 'max_link_speed' => $say($l)[0], 'max_link_width' => $l[1]]);
        }
        $at .= "/$id";
        $this->files($at, ['class' => $class, 'vendor' => $vendor, 'device' => $device, 'max_link_speed' => $say($max)[0], 'max_link_width' => $max === null ? 255 : $max[1],
            'current_link_speed' => $say($now)[0], 'current_link_width' => $say($now)[1]] + $more);
        @symlink("{$this->dir}/$at", "{$this->dir}/pci/$id");
        foreach ($disks as $dev) {
            @mkdir("{$this->dir}/$at/ata1/host0/block/$dev", 0700, true);
            @symlink("{$this->dir}/$at/ata1/host0/block/$dev", "{$this->dir}/block/$dev");
        }
    }

    /** A server at home, like the one it was read from. $slot: what the first NVMe's slot gives */
    public function home(array $nvme = ['nvme0n1', 'nvme1n1'], array $on = [['sdb', 'sdc', 'sdd'], ['sde', 'sdf']], array $slot = [8, 4]): void
    {
        $this->board();
        $this->cpu('Example 7 5800 8-Core Processor', 8, 16, [52000, 85000, 105000]);
        $this->ram([32, 0, 32, 0], 'DDR4', 3200, 3200);
        foreach ($nvme as $i => $dev) {
            $this->card(sprintf('0000:%02x:00.0', 0x10 + $i), '0x010802', '0x144d', '0xa810', [sprintf('0000:00:%s.%d', $i < 8 ? '1b' : '1d', $i % 8) => $i === 0 ? $slot : [16, 4]], [16, 4], $i === 0 ? $slot : [16, 4], [$dev], ["nvme/nvme$i/model" => 'Example NVMe 2TB']);
        }
        $this->card('0000:05:00.0', '0x010700', '0x1def', '0x0001', ['0000:00:05.0' => [16, 8]], [8, 8], [8, 8], $on[0] ?? []);
        $this->card('0000:00:17.0', '0x010601', '0x8086', '0x7f62', [], null, null, $on[1] ?? []);
        $this->card('0000:06:00.0', '0x020000', '0x1def', '0x0002', ['0000:00:06.0' => [8, 4]], [8, 4], [8, 4]);
        $this->card('0000:07:00.0', '0x030000', '0x1def', '0x0003', ['0000:00:07.0' => [32, 16]], [16, 16], [2, 16]);
    }

    /** @param array<string, array<string, mixed>> $disks */
    public function look(array $disks = []): ?array
    {
        return hippoServer(['server' => $this->paths()], $disks);
    }
}

function testHippoServer(): void
{
    $tmp = sys_get_temp_dir() . '/uso-hipposerver-' . getmypid();
    try {
        $lab = new HippoServerLab("$tmp/a");
        same('hippo server: no places to read it from: nothing about it', null, hippoServer([], []));
        same('hippo server: nothing readable: every part is missing, nothing is wrong', ['virtual' => false, 'board' => null, 'cpu' => null, 'ram' => null, 'cards' => [], 'odd' => []], $lab->look());
        $lab->board();
        $lab->cpu('Intel(R) Core(TM) Ultra 7 265K', 20, 20);
        $lab->ram([0, 64, 0, 64]);
        $s = $lab->look();
        same('hippo server: the board by the name people know, its BIOS with the date, its battery', ['name' => 'Example X570 HOME', 'bios' => 'F21', 'date' => '2026-06-11', 'battery' => 3.17, 'low' => false], $s['board']);
        same('hippo server: the CPU: cores and threads counted, how warm, where it brakes itself, that it never had to',
            ['name' => 'Intel Core Ultra 7 265K', 'seats' => 1, 'cores' => 20, 'threads' => 20, 'temp' => 61, 'hot' => 85, 'max' => 105, 'braked' => ['n' => 0, 's' => 0], 'long' => false], $s['cpu']);
        same('hippo server: the memory: modules, slots, speed, no ECC', ['bytes' => 128 * 1024 ** 3, 'type' => 'DDR5', 'modules' => 2, 'slots' => 4, 'speed' => 6400, 'can' => 6400, 'ecc' => false, 'slow' => false, 'test' => true], $s['ram']);
        same('hippo server: … nothing stands out', [], $s['odd']);
        same('hippo server: the BIOS is asked for the memory only: no serial numbers', ["-q -t 16,17"], array_values(array_unique(file("$tmp/a/asked", FILE_IGNORE_NEW_LINES))));

        // names a maker never filled in, dates that are none
        foreach ([['To Be Filled By O.E.M.', 'Default string', 'x.x', '13/45/2020', ['', '', null]], ['ASUSTeK COMPUTER INC.', 'PRIME B650-PLUS', '3222', '01/02/2025', ['ASUSTeK PRIME B650-PLUS', '3222', '2025-01-02']],
            ['Gigabyte Technology Co., Ltd.', 'Gigabyte B550', 'F2', '', ['Gigabyte B550', 'F2', null]], ['Supermicro', 'X11SCH-F', '1.9', '10/10/2023', ['Supermicro X11SCH-F', '1.9', '2023-10-10']]] as [$maker, $name, $bios, $date, $want]) {
            $lab->board($maker, $name, $bios, $date);
            $b = $lab->look()['board'];
            same("hippo server: the board «$maker» «$name»", $want, [$b['name'], $b['bios'], $b['date']]);
        }
        // the battery: nine tenths of 3 V; what can't be a battery's voltage isn't one
        foreach ([[2700, 2.7, false], [2699, 2.7, true], [2210, 2.21, true], [1610, null, false], [16, null, false], [4080, null, false]] as [$mv, $volt, $low]) {
            $lab->board(battery: $mv);
            $s = $lab->look();
            same("hippo server: the battery at $mv mV", [$volt, $low, $low ? ['battery'] : []], [$s['board']['battery'], $s['board']['low'], $s['odd']]);
        }
        // two chips that both say Vbat: the one that is wired to it counts, whichever comes first
        foreach ([[2110, 3104], [3104, 2110]] as [$one, $two]) {
            $lab->board(battery: $one);
            $lab->files('hwmon/hwmon10', ['name' => 'it8792', 'in7_label' => 'Vbat', 'in7_input' => $two]);
            same("hippo server: two chips say $one and $two mV: the battery is the higher one", [3.1, false], [$lab->look()['board']['battery'], $lab->look()['board']['low']]);
        }
        hardeningRm("$tmp/a/hwmon/hwmon10");
        $lab->board(battery: 3168);

        // the CPU
        foreach ([['AMD Ryzen 7 5800X 8-Core Processor', 'AMD Ryzen 7 5800X'], ['Intel(R) Xeon(R) CPU E5-2680 v4 @ 2.40GHz', 'Intel Xeon E5-2680 v4'], ['Intel(R) Core(TM) i5-8500 CPU @ 3.00GHz', 'Intel Core i5-8500'], ['AMD EPYC 7302P 16-Core Processor', 'AMD EPYC 7302P'],
            ['AMD Opteron(tm) Processor 6376', 'AMD Opteron 6376'], ['AMD FX(tm)-8350 Eight-Core Processor', 'AMD FX-8350'], ['AMD Ryzen 5 5600G with Radeon Graphics', 'AMD Ryzen 5 5600G'], ['Intel(R) N100', 'Intel N100']] as [$raw, $want]) {
            $lab->cpu($raw, 8, 16);
            $c = $lab->look()['cpu'];
            same("hippo server: the CPU «$raw»", [$want, 8, 16], [$c['name'], $c['cores'], $c['threads']]);
        }
        $lab->cpu('AMD Ryzen 7 5800X 8-Core Processor', 8, 16, [58000, 70000], null, driver: 'k10temp');
        $c = $lab->look()['cpu'];
        same('hippo server: AMD\'s driver has 70 °C that are none of the CPU\'s own: no limit, and it counts no braking: nothing said of it', [58, null, null, null, false], [$c['temp'], $c['hot'], $c['max'], $c['braked'], $c['long']]);
        $lab->cpu('AMD Ryzen Threadripper 1950X 16-Core Processor', 16, 32, [77000], null, driver: 'k10temp');
        $lab->files('hwmon/hwmon2', ['temp1_label' => 'Tctl', 'temp2_label' => 'Tdie', 'temp2_input' => 50000]);
        same('hippo server: … where the driver knows how warm it really is, that, not what the fans go by', 50, $lab->look()['cpu']['temp']);
        foreach ([['a short peak', 5000, 86400, 5, false], ['ten minutes in a day', 600000, 86400, 600, true], ['ten minutes in a hundred days', 600000, 8640000, 600, false], ['fifty seconds right after the start', 50000, 300, 50, false]] as [$what, $ms, $up, $secs, $long]) {
            $lab->cpu('Example', 4, 4, braked: [12, $ms], up: $up);
            $s = $lab->look();
            same("hippo server: braked for the heat: $what", [['n' => 12, 's' => $secs], $long, $long ? ['hot'] : []], [$s['cpu']['braked'], $s['cpu']['long'], $s['odd']]);
        }
        $lab->cpu('Example', 4, 4);

        // the memory
        // slower than its label is said, never called noticeable: mostly the CPU or the board can do no more
        foreach ([['the profile off, or a CPU that can do no more', 6000, 4800, 'None', true, false], ['faster than its label says (XMP)', 2133, 3200, 'None', false, false], ['a little below', 3200, 2933, 'Multi-bit ECC', false, true], ['nobody says whether it has ECC', 3200, 3200, 'Unknown', false, null]] as [$what, $can, $speed, $ecc, $slow, $has]) {
            $lab->ram([16, 16], 'DDR4', $can, $speed, $ecc, false);
            $s = $lab->look();
            same("hippo server: memory, $what", [$slow, $has, $speed, $can, false, []], [$s['ram']['slow'], $s['ram']['ecc'], $s['ram']['speed'], $s['ram']['can'], $s['ram']['test'], $s['odd']]);
        }
        $lab->ram([8, 8], 'DDR3', 1600, 800);
        same('hippo server: memory whose BIOS says the clock instead of the transfers: no speed, nothing slow', [null, false], [$lab->look()['ram']['speed'], $lab->look()['ram']['slow']]);
        $lab->ram([16, 16], 'DDR4', 3200, 3200, 'Multi-bit ECC');
        foreach ([[72, true], [64, null]] as [$total, $has]) {
            file_put_contents("$tmp/a/dmidecode", preg_replace('/Total Width: \d+ bits/', "Total Width: $total bits\n\tData Width: 64 bits", (string) preg_replace('/\n\tData Width: 64 bits/', '', (string) file_get_contents("$tmp/a/dmidecode"))));
            same("hippo server: the BIOS says ECC, the modules are $total bits wide: " . ($has ? 'they have it' : 'not said'), $has, $lab->look()['ram']['ecc']);
        }
        $lab->ram([4, 4, 4, 4], 'LPDDR5', 6400, 6400);
        file_put_contents("$tmp/a/dmidecode", str_replace('Form Factor: DIMM', 'Form Factor: Row Of Chips', (string) file_get_contents("$tmp/a/dmidecode")));
        same('hippo server: memory that is soldered on: its size and speed, no modules, no slots', [16 * 1024 ** 3, 'LPDDR5', 0, 0, 6400], array_slice(array_values($lab->look()['ram']), 0, 5));
        $lab->ram([32, 0]);
        file_put_contents("$tmp/a/dmidecode", str_replace("\nEOF\n", "\nPhysical Memory Array\n\tUse: Flash Memory\n\tError Correction Type: None\n\nMemory Device\n\tSize: 16 MB\n\tForm Factor: Chip\n\tType: Flash\n\nEOF\n", (string) file_get_contents("$tmp/a/dmidecode")));
        same('hippo server: the chip the BIOS lies in is no memory of the server', [1, 2, 32 * 1024 ** 3], [$lab->look()['ram']['modules'], $lab->look()['ram']['slots'], $lab->look()['ram']['bytes']]);
        file_put_contents("$tmp/a/dmidecode", "#!/bin/sh\nexit 1\n");
        $m = $lab->look()['ram'];
        same('hippo server: the BIOS says nothing: only how much the kernel has', [true, 0, 0, null, null], [$m['bytes'] > 0, $m['modules'], $m['slots'], $m['speed'], $m['ecc']]);

        // a virtual machine: what lies below isn't its own
        $lab = new HippoServerLab("$tmp/vm");
        $lab->home();
        $lab->cpu('Example', 4, 4, flags: 'fpu vme hypervisor lahf_lm');
        $s = $lab->look();
        same('hippo server: a virtual machine: its CPU and memory as given, no board, no cards, nothing judged, no memory test', [true, null, 4, null, [], [], false, 0],
            [$s['virtual'], $s['board'], $s['cpu']['cores'], $s['cpu']['temp'], $s['cards'], $s['odd'], $s['ram']['test'], $s['ram']['modules']]);
    } finally {
        hardeningRm($tmp);
    }
}

function testHippoServerCards(): void
{
    $tmp = sys_get_temp_dir() . '/uso-hippocards-' . getmypid();
    try {
        $hdd = fn (string $dev): array => ['device' => $dev, 'rotational' => '1'];
        $ssd = fn (string $dev): array => ['device' => $dev, 'rotational' => '0'];
        // as it is on the board it was read from
        $lab = new HippoServerLab("$tmp/a");
        $lab->card('0000:01:00.0', '0x010802', '0x144d', '0xa810', ['0000:00:01.0' => [16, 4]], [32, 4], [16, 4], ['nvme1n1'], ['nvme/nvme1/model' => 'Samsung SSD 9100 PRO with Heatsink 8TB  ']);
        $lab->card('0000:82:00.0', '0x010802', '0x144d', '0xa810', ['0000:00:1b.4' => [16, 4]], [16, 4], [16, 4]);
        $lab->card('0000:86:00.0', '0x010601', '0x1b21', '0x1166', ['0000:00:1c.4' => [16, 4]], [8, 2], [8, 2], ['sdg', 'sdh', 'sdi']);
        $lab->card('0000:00:17.0', '0x010601', '0x8086', '0x7f62', [], null, null, ['sdb', 'sdc']);
        $lab->card('0000:00:02.0', '0x030000', '0x8086', '0x7d67', [], null, null, [], ['power/runtime_status' => 'suspended']);
        $lab->card('0000:00:0b.0', '0x120000', '0x8086', '0xad1d', [], null, null);
        $lab->card('0000:83:00.0', '0x020000', '0x8086', '0x125c', ['0000:00:1c.0' => [16, 1]], [5, 1], [5, 1]);
        $lab->card('0000:02:00.0', '0x030000', '0x10de', '0x2c05', ['0000:00:06.0' => [32, 16]], [32, 16], [2, 16]);
        $lab->card('0000:02:00.1', '0x040300', '0x10de', '0x22e9', ['0000:00:06.0' => [32, 16]], [32, 16], [2, 16]);
        $disks = ['flash' => ['device' => 'sdg', 'type' => 'Flash', 'rotational' => '0'], 'parity' => $hdd('sdb'), 'disk1' => $hdd('sdc'), 'mother' => $ssd('sdg'), 'disk2' => $hdd('sdh'), 'master' => $ssd('nvme1n1'), 'dev1' => $hdd('sdi'), 'gone' => ['device' => '']];
        $s = $lab->look($disks);
        same('hippo cards: which there are, what hangs on each, what holds them back — the slower slot first; what is built in and has no disk isn\'t named, the start disk not twice', [
            ['0000:01:00.0', 'nvme', 'Samsung SSD 9100 PRO with Heatsink 8TB', ['master'], 'slot'], ['0000:82:00.0', 'nvme', 'Samsung NVMe SSD 9100 PRO', [], 'ok'],
            ['0000:00:17.0', 'disk', 'Intel 800 Series Chipset Family SATA Controller (AHCI)', ['parity', 'disk1'], null], ['0000:86:00.0', 'disk', 'ASMedia ASM1166 Serial ATA Controller', ['mother', 'disk2', 'dev1'], 'ok'],
            ['0000:83:00.0', 'net', 'Intel Ethernet Controller I226-V', [], 'ok'], ['0000:02:00.0', 'gpu', 'NVIDIA GeForce RTX 5070 Ti', [], 'ok'],
        ], array_map(fn (array $c): array => [$c['id'], $c['kind'], $c['name'], $c['disks'], $c['why']], $s['cards']));
        same('hippo cards: a slot slower than its card: both named, no fault', [['gen' => '5.0', 'width' => 4, 'speed' => 15.8], ['gen' => '4.0', 'width' => 4, 'speed' => 7.9], []], [$s['cards'][0]['can'], $s['cards'][0]['slot'], $s['odd']]);

        // $kind: class · way · its most · now
        $one = function (string $class, array $way, array $max, ?array $now, array $on = [], array $more = []) use ($tmp, $hdd): array {
            static $n = 0;
            $lab = new HippoServerLab("$tmp/one" . ++$n);
            $lab->card('0000:09:00.0', $class, '0x1def', '0x0001', $way, $max, $now, $on, $more);
            $s = $lab->look(array_combine(array_map(fn ($i) => 'disk' . ($i + 1), array_keys($on)), array_map($hdd, $on)));
            return [$s['cards'][0]['why'], $s['odd'], $s['cards'][0]['tight'], $s['cards'][0]['slot']];
        };
        $port = ['0000:00:01.0' => [16, 4]];
        same('hippo cards: an NVMe with two of its four lanes: said, but no fault: slots are wired like that', ['below', []], array_slice($one('0x010802', $port, [16, 4], [16, 2]), 0, 2));
        same('hippo cards: … a controller at a slower speed too', ['below', []], array_slice($one('0x010700', $port, [8, 4], [5, 4]), 0, 2));
        same('hippo cards: … a slot that gives less and a card that doesn\'t even take that: said', 'below', $one('0x010802', $port, [32, 4], [8, 4])[0]);
        same('hippo cards: a graphics card and a network card take their speed down by themselves: said of none', ['ok', 'ok'], [$one('0x030000', ['0000:00:01.0' => [16, 16]], [16, 16], [2, 16])[0], $one('0x020000', $port, [8, 4], [2, 4])[0]]);
        same('hippo cards: … a network card with fewer lanes than both can: said', 'below', $one('0x020000', $port, [8, 4], [8, 1])[0]);
        $lab = new HippoServerLab("$tmp/idle");
        $lab->card('0000:09:00.0', '0x030000', '0x1def', '0x0003', ['0000:00:01.0' => [16, 16]], [16, 16], [2, 8]);
        same('hippo cards: … a graphics card on half its lanes: they count, not the speed it has at rest', ['below', ['gen' => '4.0', 'width' => 8, 'speed' => 15.8]], [$lab->look()['cards'][0]['why'], $lab->look()['cards'][0]['now']]);
        // Radeon and Arc bring a switch of their own: ×16 inside a card of eight lanes, or 2.5 GT/s ×1
        foreach ([[[16, 16], [16, 16]], [[2, 1], [2, 1]]] as [$max, $now]) {
            same("hippo cards: a graphics card behind a switch of its own that says ×$max[1]: nothing said of its slot", [null, null], (fn (array $x): array => [$x[0], $x[3]])($one('0x030000', ['0000:00:01.0' => [16, 16], '0000:03:00.0' => [16, 8], '0000:04:00.0' => [16, 16]], $max, $now)));
        }
        same('hippo cards: one in a case outside: its cable says nothing true', [null, null], (fn (array $x): array => [$x[0], $x[3]])($one('0x010802', $port, [16, 4], [2, 4], [], ['removable' => 'removable'])));
        same('hippo cards: … a graphics card in a slot of four lanes: held back by it', 'slot', $one('0x030000', $port, [16, 16], [2, 4])[0]);
        same('hippo cards: the narrowest place on the way counts, not only the next one', ['slot', ['gen' => '3.0', 'width' => 4, 'speed' => 3.9]], (fn (array $x): array => [$x[0], $x[3]])($one('0x010802', ['0000:00:01.0' => [8, 4], '0000:03:00.0' => [8, 4], '0000:04:01.0' => [16, 4]], [16, 4], [16, 4])));
        same('hippo cards: a link nobody knows: nothing said of it', [null, []], array_slice($one('0x010802', $port, [16, 4], null), 0, 2));
        same('hippo cards: a card that saves power: left asleep, its link not read', ['asleep', []], array_slice($one('0x030000', $port, [16, 4], [2, 4], [], ['power/runtime_status' => 'suspended']), 0, 2));
        same('hippo cards: eight hard disks on one lane: more than it carries at once', ['n' => 8, 'need' => 2.0, 'have' => 0.8], $one('0x010700', ['0000:00:01.0' => [8, 1]], [8, 8], [8, 1], ['sda', 'sdb', 'sdc', 'sdd', 'sde', 'sdf', 'sdg', 'sdh'])[2]);
        same('hippo cards: … three on two lanes: enough', null, $one('0x010601', $port, [8, 2], [8, 2], ['sda', 'sdb', 'sdc'])[2]);

        // two ports, one card
        $lab = new HippoServerLab("$tmp/ports");
        foreach (['0000:0a:00.0', '0000:0a:00.1'] as $id) {
            $lab->card($id, '0x020000', '0x1def', '0x0002', $port, [5, 4], [5, 4]);
        }
        same('hippo cards: a network card with two ports is one card', [['0000:0a:00.0', 'Example 10-Gigabit X540-AT2']], array_map(fn (array $c): array => [$c['id'], $c['name']], $lab->look()['cards']));
        $lab = new HippoServerLab("$tmp/half");
        $lab->card('0000:0a:00.0', '0x020000', '0x1def', '0x0002', $port, [5, 4], [5, 4], [], ['power/runtime_status' => 'suspended']);
        $lab->card('0000:0a:00.1', '0x020000', '0x1def', '0x0002', $port, [5, 4], [5, 4]);
        same('hippo cards: … one port asleep, the other at work: the card is awake', [['0000:0a:00.0', 'ok', 4]], array_map(fn (array $c): array => [$c['id'], $c['why'], $c['now']['width'] ?? null], $lab->look()['cards']));
        $lab->card('0000:0a:10.0', '0x020000', '0x1def', '0x0004', $port, [5, 4], [5, 4], [], ['physfn/class' => '0x020000']);
        $lab->card('0000:00:1f.2', '0x010601', '0x8086', '0x7f62', [], null, null, ['sdx']);
        same('hippo cards: a share of a card, made for a virtual machine, is none; what is built in says so', [['0000:00:1f.2', true], ['0000:0a:00.0', false]], array_map(fn (array $c): array => [$c['id'], $c['built']], $lab->look(['disk1' => $hdd('sdx')])['cards']));
        $php = (string) file_get_contents(dirname(__DIR__) . '/agent/desks/hippocrash-server.php');
        same('hippo cards: he runs one program for all of it, never one that reads the cards or a disk', [1, ['dmidecode']], [preg_match_all('/\brun\(\[/', $php), preg_match_all('/run\(\[\$p\[\'(\w+)\'\]/', $php, $m) ? $m[1] : []]);
    } finally {
        hardeningRm($tmp);
    }
}

/** The page: every kind and reason has its words and its picture, the search finds each part and lands on it */
function testHippoServerPage(): void
{
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    $en = langFile(OFFICE_WEB . '/desks/hippocrash/lang/en.json');
    $kinds = array_values(array_unique(HIPPO_CARDS));
    sort($kinds);
    preg_match("/const CARD = \\[([^\\]]+)\\];/", $js, $m);
    $page = array_map(fn (string $x): string => trim($x, " '"), explode(',', $m[1] ?? ''));
    sort($page);
    same('hippo server page: the agent\'s kinds of cards, each with its word', [$kinds, []], [$page, array_values(array_filter($kinds, fn (string $k): bool => !isset($en["server.kind.$k"])))]);
    same('hippo server page: … and its picture, the board, the CPU and the memory too', [], array_values(array_filter([...$kinds, 'board', 'cpu', 'ram'], fn (string $k): bool => preg_match("/^  $k: \\[\\['/m", $js) !== 1)));
    foreach (['server.board', 'server.cpu', 'server.ram', 'server.test', 'server.cards'] as $k) {
        same("hippo server page: the search knows «{$k}» and lands on it", [true, true], [str_contains($js, "{ kind: 'section', key: '$k', route: `#/\${ID}/server`"), str_contains($js, "Office.place('$k'")]);
    }
    check('hippo server page: … each card by its name, on its own row', str_contains($js, 'at(c.name,') && str_contains($js, 'Office.place(`server:${c.id}`'));
    check('hippo server page: … and a disk without a place, its group open', str_contains($js, '`#/${ID}/smart/${d.name}`') && str_contains($js, 'Office.reveal(`smart:${one[1]}`)'));
}
