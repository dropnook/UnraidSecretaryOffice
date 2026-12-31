<?php
declare(strict_types=1);

/*
 * What Docker says its data takes — the ONE place that asks Docker's /system/df (2.1.1, K22).
 *
 * `docker system df` always counts everything: it walks every container's own layer and every volume. On a server with
 * many layers (ZFS) that takes minutes, and it goes on inside dockerd after whoever asked has given up (measured
 * 2026-12-31, Docker 29.8.2: a question cut after 0.3 s cost dockerd as much as a whole one, and asked again at once it
 * cost it twice). So the API is asked for one part at a time (`type`, since API 1.42 / Docker 23), and by these rules:
 *   build cache  from Docker's own records, quick: when someone opens or renews Ms. Dustdevil's page, and after images
 *                or the build cache were removed — never at the agent's start, from a tick or by her schedule
 *   the rest     images, containers, volumes: only on the person's click (space.php), in a process of its own
 *   no answer    is «unknown», never 0 — and never asked again by itself, not after a restart either: only on a click
 * Sizes are Docker's bytes, never read back from a rounded text.
 */

/** The parts as the page names them => the API's `type` */
const DOCKER_DISK_TYPES = ['images' => 'image', 'containers' => 'container', 'volumes' => 'volume', 'cache' => 'build-cache'];
/** What `/build/prune` without `all` leaves: BuildKit's own records and the images of a Dockerfile's `# syntax=` line */
const DOCKER_DISK_CACHE_KEPT = ['internal', 'frontend'];

/** The question for one part: `verbose` brings the single entries from API 1.52 on; older ones always send them */
function dockerDiskPath(string $part): string
{
    return '/system/df?type=' . DOCKER_DISK_TYPES[$part] . '&verbose=1';
}

/**
 * One part asked (houseDockerApi(): the house's wait and quiet time).
 *
 * @return array{ok: bool, why: ?string, data: ?array<string, ?int>} why: «slow» (no answer in time), «answer» (one that can't be read)
 */
function dockerDiskAsk(string $part, int $wait = HOUSE_DOCKER_WAIT): array
{
    [$exit, $code, $body] = houseDockerApi(dockerDiskPath($part), $wait);
    return dockerDiskAnswer($part, $exit, $code, $body);
}

/** @return array{ok: bool, why: ?string, data: ?array<string, ?int>} */
function dockerDiskAnswer(string $part, int $exit, int $code, string $body): array
{
    if ($exit === 124) {
        return ['ok' => false, 'why' => 'slow', 'data' => null];
    }
    $j = $exit === 0 && $code === 200 ? json_decode($body, true) : null;
    $data = is_array($j) ? dockerDiskRead($part, $j) : null;
    return ['ok' => $data !== null, 'why' => $data === null ? 'answer' : null, 'data' => $data];
}

/**
 * Docker's answer for one part, in both shapes: `<Part>Usage` {TotalCount, ActiveCount, TotalSize, Reclaimable, Items}
 * (API 1.52 on; Go leaves out what is 0) and the lists `Images`, `Containers`, `Volumes`, `BuildCache` before it, added up
 * as the docker command does. null: neither is there — not read, never 0.
 *
 * @return ?array<string, ?int> {size, reclaimable, count, active}; the cache also {offered, shared, in_use}
 */
function dockerDiskRead(string $part, array $j): ?array
{
    [$old, $new] = ['images' => ['Images', 'ImageUsage'], 'containers' => ['Containers', 'ContainerUsage'],
                    'volumes' => ['Volumes', 'VolumeUsage'], 'cache' => ['BuildCache', 'BuildCacheUsage']][$part];
    $usage = is_array($j[$new] ?? null) ? $j[$new] : null;
    if ($part === 'cache') {
        if ($usage === null && !array_key_exists($old, $j)) {
            return null;
        }
        $items = $usage['Items'] ?? $j[$old] ?? [];                 // an empty list is `null` in Go's words: the key alone says «none»
        // entries counted but not listed: not read, never 0
        return is_array($items) && ($items || ($usage['TotalCount'] ?? 0) === 0) ? dockerDiskCache($items) : null;
    }
    if ($usage !== null) {
        $n = fn (string $k): ?int => is_int($usage[$k] ?? 0) ? max(0, $usage[$k] ?? 0) : null;
        $out = ['size' => $n('TotalSize'), 'reclaimable' => $n('Reclaimable'), 'count' => $n('TotalCount'), 'active' => $n('ActiveCount')];
        return in_array(null, $out, true) ? null : $out;
    }
    if (!array_key_exists($old, $j) || !is_array($list = $j[$old] ?? [])) {
        return null;
    }
    $size = $back = $active = 0;
    foreach ($list as $x) {
        $x = is_array($x) ? $x : [];
        if ($part === 'images') {
            // the layers' sum counts shared ones once; what the used images hold alone is not to be had back
            $used = (int) ($x['Containers'] ?? 0) > 0;
            $active += $used ? 1 : 0;
            $back -= $used && (int) ($x['Size'] ?? -1) >= 0 && (int) ($x['SharedSize'] ?? -1) >= 0 ? (int) $x['Size'] - (int) $x['SharedSize'] : 0;
            continue;
        }
        $bytes = max(0, (int) ($part === 'containers' ? $x['SizeRw'] ?? 0 : $x['UsageData']['Size'] ?? 0));       // -1: not known
        $used = $part === 'containers' ? in_array($x['State'] ?? '', ['running', 'paused', 'restarting'], true) : (int) ($x['UsageData']['RefCount'] ?? 0) > 0;
        $size += $bytes;
        $back += $used ? 0 : $bytes;
        $active += $used ? 1 : 0;
    }
    if ($part === 'images') {
        if (!is_int($j['LayersSize'] ?? 0)) {
            return null;
        }
        $size = $j['LayersSize'] ?? 0;
        $back = max(0, $size + $back);
    }
    return ['size' => $size, 'reclaimable' => $back, 'count' => count($list), 'active' => $active];
}

/**
 * The build cache's entries added up. `reclaimable` is exactly what `/build/prune` without `all` takes (compared on Docker
 * 29.8.2 to the byte): not what a build uses right now (InUse), not what images hold too (Shared — it comes free once the
 * image is gone, and is offered then), not BuildKit's own records.
 *
 * @return ?array{size:int, reclaimable:int, count:int, active:int, offered:int, shared:int, in_use:int} null: an entry without a size
 */
function dockerDiskCache(array $items): ?array
{
    $out = ['size' => 0, 'reclaimable' => 0, 'count' => count($items), 'active' => 0, 'offered' => 0, 'shared' => 0, 'in_use' => 0];
    foreach ($items as $x) {
        if (!is_array($x) || !is_int($x['Size'] ?? 0)) {
            return null;
        }
        $bytes = max(0, $x['Size'] ?? 0);
        $out['size'] += $bytes;
        if (!empty($x['InUse'])) {
            $out['active']++;
            $out['in_use'] += $bytes;
        } elseif (!empty($x['Shared'])) {
            $out['shared'] += $bytes;
        } elseif (!in_array($x['Type'] ?? '', DOCKER_DISK_CACHE_KEPT, true)) {
            $out['offered']++;
            $out['reclaimable'] += $bytes;
        }
    }
    return $out;
}
