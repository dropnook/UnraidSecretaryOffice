<?php
declare(strict_types=1);

/*
 * The one reader of what the kernel says about a mounted btrfs in /sys/fs/btrfs (2.0.4): RAM, no command, no disk woken. Nobody else in the
 * office reads there, and this only what stands in BTRFS_SYS_LISTS and BTRFS_SYS_FILES (tests/diskstate-tests.php, testNothingReadsDevinfo).
 *
 * WHY: NOTHING IS EVER READ BELOW <uuid>/devinfo/, not one file, not once. When a missing device is removed from a btrfs (Unraid does that
 * by itself at an array start without it), Linux up to 6.18 at least frees the device and leaves its folder there (fs/btrfs/volumes.c,
 * btrfs_rm_device(): the entry goes only `if (device->bdev_file)`; later kernels remove it for a missing device too). Every read in it is a
 * kernel oops that kills the reader and leaves the kernel damaged (uso-test4, 6.18.64-Unraid, 2026-12-24: 91 of them in half a minute). The
 * folder looks like any other, so there is no telling beforehand. A device's counters come from the tool: diskstateBtrfsStats().
 *
 * What is read here is taken down before it is freed, waiting for its readers: allocation/<kind>/<profile> (block-group.c,
 * btrfs_remove_block_group(): kobject_del(), then kobject_put()), devices/ (links alone), exclusive_operation and generation (sysfs.c,
 * btrfs_sysfs_remove_mounted()).
 */

const BTRFS_SYS = '/sys/fs/btrfs';
const BTRFS_SYS_FS = '[0-9A-Za-z-]{1,64}';           // a file system's folder: its UUID
/** Lists of names: every file system · its block devices · the kinds of chunks · a kind's profiles (folders; the figures beside them are none) */
const BTRFS_SYS_LISTS = '~^(?:|' . BTRFS_SYS_FS . '/(?:devices|allocation(?:/(?:data|metadata|system|mixed))?))$~D';
const BTRFS_SYS_FILES = '~^' . BTRFS_SYS_FS . '/(?:exclusive_operation|generation|allocation/(?:data|metadata|system|mixed)/[a-z0-9]{1,16}/total_bytes)$~D';

/** Where $what lies below $root (the tests' stand-in) — refused, loudly, when it isn't on the list: a new thing to read is looked up in the kernel's source first */
function btrfsSysPath(string $what, string $list, string $root): string
{
    if (!preg_match($list, $what)) {
        throw new LogicException("Never to be read: $what (agent/lib/btrfssys.php)");
    }
    return $what === '' ? $root : "$root/$what";
}

/**
 * The names of one of its lists ([] when it isn't there)
 *
 * @return list<string>
 */
function btrfsSysList(string $what, string $root = BTRFS_SYS): array
{
    $path = btrfsSysPath($what, BTRFS_SYS_LISTS, $root);
    $names = array_filter(@scandir($path) ?: [], fn (string $n): bool => preg_match('~^' . ($what === '' ? BTRFS_SYS_FS : '[^.].*') . '$~D', $n) === 1);
    return array_values(str_contains($what, '/allocation/') ? array_filter($names, fn (string $n): bool => is_dir("$path/$n")) : $names);
}

/** One of its files' text ('' when it isn't there) */
function btrfsSysText(string $what, string $root = BTRFS_SYS): string
{
    return trim((string) @file_get_contents(btrfsSysPath($what, BTRFS_SYS_FILES, $root), false, null, 0, 64));
}
