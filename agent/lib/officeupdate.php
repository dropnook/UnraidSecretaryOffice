<?php
declare(strict_types=1);

/*
 * Is the office up to date? — the caretaker's question.
 *
 * Once a day he asks GitHub for the latest release and compares it with the
 * running version. Unraid's plugin manager does the update; he only points
 * there.
 */

const OFFICE_REPO        = 'dropnook/UnraidSecretaryOffice';
const OFFICE_RELEASE_API = 'https://api.github.com/repos/' . OFFICE_REPO . '/releases/latest';
const OFFICE_CHECK_EVERY = 86400;

function officeUpdateFile(): string
{
    return DATA_DIR . '/office-update.json';
}

/** The cached answer as the page may use it: a version number, and a link only to the repository's page on GitHub */
function officeUpdateClean(array $cache): array
{
    if (isset($cache['latest']) && !(is_string($cache['latest']) && preg_match('/^\d{1,4}(\.\d{1,4}){1,3}\z/', $cache['latest']))) {
        unset($cache['latest']);
    }
    if (isset($cache['url']) && !(is_string($cache['url']) && str_starts_with($cache['url'], 'https://github.com/' . OFFICE_REPO . '/'))) {
        $cache['url'] = '';
    }
    return $cache;
}

/** What the page shows: running version, latest release */
function officeUpdateInfo(bool $force = false): array
{
    $cache = readJson(officeUpdateFile()) ?? [];
    if ($force || time() - (int) ($cache['checked'] ?? 0) > OFFICE_CHECK_EVERY) {
        $cache = officeUpdateFetch();
        writeAtomic(officeUpdateFile(), jsonEncode($cache));
    }
    $cache = officeUpdateClean($cache);         // also what lies in the file (others may have changed it)
    $latest = $cache['latest'] ?? null;
    return $cache + [
        'version'   => AGENT_VERSION,
        'newer'     => $latest !== null && version_compare(ltrim($latest, 'v'), AGENT_VERSION, '>'),
    ];
}

function officeUpdateFetch(): array
{
    [$exit, $out, $err] = hostNet(['curl', '-s', '-S', '-m', '15', '--proto', '=https', '--max-filesize', '1048576', '-H', 'Accept: application/vnd.github+json',
                                   '-w', '\n%{http_code}', OFFICE_RELEASE_API], 20);
    $code = (int) substr((string) strrchr(rtrim($out), "\n"), 1);
    $body = json_decode(substr($out, 0, (int) strrpos(rtrim($out), "\n")), true);
    if ($exit !== 0) {
        return ['checked' => time(), 'error' => 'offline', 'detail' => trim($err)];
    }
    if ($code === 404) {
        return ['checked' => time(), 'error' => 'not_public'];       // private repository, or no release yet
    }
    if ($code !== 200 || !is_array($body) || empty($body['tag_name'])) {
        return ['checked' => time(), 'error' => 'github', 'detail' => "HTTP $code"];
    }
    return officeUpdateClean(['checked' => time(), 'latest' => ltrim((string) $body['tag_name'], 'v'), 'name' => (string) ($body['name'] ?? ''),
            'url' => (string) ($body['html_url'] ?? ''), 'published' => strtotime((string) ($body['published_at'] ?? '')) ?: null]);
}

/*
 * The running release's day and the last releases' notes — read from the installed .plg on the flash, never from
 * GitHub (works offline, no network call). Its version is the plugin's date (2026.12.05, a letter for a second release
 * that day); its <CHANGES> block (plugin/build.sh's @CHANGES@, filled by .github/workflows/plugin.yml) holds this
 * release's notes and the ones before it, each headed `### <office version> (<plugin version>)`, then `## New` /
 * `## Fixed` … and `- ` bullets. Parsed into a plain structure (the page builds text nodes from it, never HTML);
 * kept per file (path, mtime, size): the agent runs for weeks, the file changes only with an update.
 */
const OFFICE_NOTES_MAX   = 10;          // releases shown
const OFFICE_NOTES_BYTES = 1048576;     // read at most this much of the .plg
const OFFICE_NOTES_LINES = 80;          // lines kept per release
const OFFICE_NOTES_CHARS = 1500;        // characters kept per line

function officePlgFile(): string
{
    return $GLOBALS['officePlgFile'] ?? HOUSE_PLUGINS . '/unraid-secretary-office.plg';
}

/**
 * Which .plg is on the flash now: path, mtime, size and inode, '' when there is none. On an update Unraid's plugin
 * script starts the new agent (the install's restart) a few seconds BEFORE it writes the new .plg to the flash, so
 * the agent's first look still reads the old one (1.99.0 on nostromo, 2026-12-06: no day, the notes from 1.98.0 on).
 */
function officePlgStamp(): string
{
    $file = officePlgFile();
    clearstatcache(true, $file);
    $st = @stat($file);
    return $st ? "$file|{$st['mtime']}|{$st['size']}|{$st['ino']}" : '';
}

/** The day a plugin version names: '2026.12.05' or '2026.12.05a' → '2026-12-05'; anything else null */
function officePluginDay(string $plugin): ?string
{
    if (!preg_match('/^(\d{4})\.(\d{2})\.(\d{2})[a-z]?\z/', $plugin, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    return "$m[1]-$m[2]-$m[3]";
}

/** One line of the notes as plain text: `**bold**` and backticks lose their markers (the page renders no markup) */
function officeNotesPlain(string $s): string
{
    $s = trim(str_replace(['**', '`'], '', $s));
    $s = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $s);
    return mb_strlen($s) > OFFICE_NOTES_CHARS ? mb_substr($s, 0, OFFICE_NOTES_CHARS - 1) . '…' : $s;
}

/**
 * The .plg's text → its plugin version, the office version it carries, and the releases' notes, newest first (as the
 * block lists them), at most OFFICE_NOTES_MAX. Without a block or a release in it: no notes, never an error.
 *
 * @return array{plugin: ?string, office: ?string, notes: list<array{version: string, plugin: ?string, day: ?string,
 *               sections: list<array{title: string, lines: list<array{kind: string, text: string}>}>}>}
 */
function officeReleaseNotesParse(string $plg): array
{
    $entity = fn (string $key): ?string => preg_match('/<!ENTITY\s+' . $key . '\s+"([^"]{1,40})"/', $plg, $m) ? $m[1] : null;
    $plugin = $entity('version');
    $office = $entity('office');
    $out = ['plugin' => $plugin !== null && preg_match('/^[0-9A-Za-z.]{1,20}\z/', $plugin) ? $plugin : null,
            'office' => $office !== null && preg_match('/^\d{1,4}(\.\d{1,4}){1,3}\z/', $office) ? $office : null, 'notes' => []];
    if (!preg_match('#<CHANGES>(.*?)</CHANGES>#s', $plg, $m)) {
        return $out;
    }
    $text = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    $notes = [];            // the releases so far; the one being read is the last
    $sec = null;            // index of its open part
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        if (preg_match('/^###\s+v?(\d{1,4}(?:\.\d{1,4}){1,3})\s*(?:\(\s*([^()]*?)\s*\))?\s*$/', $line, $h)) {
            if (count($notes) >= OFFICE_NOTES_MAX) {
                break;
            }
            $p = isset($h[2]) && preg_match('/^[0-9A-Za-z.]{1,20}\z/', $h[2]) ? $h[2] : null;
            $notes[] = ['version' => $h[1], 'plugin' => $p, 'day' => $p === null ? null : officePluginDay($p), 'sections' => []];
            $sec = null;
            continue;
        }
        $i = count($notes) - 1;
        if ($i < 0 || trim($line) === '') {
            continue;           // before the first release: nothing of ours
        }
        // the lines every release repeats: its name atop, the update hint at the end
        if (preg_match('/^\s*Unraid Secretary Office v?\d{1,4}(\.\d{1,4}){1,3}\s*$/', $line) || preg_match("/^\s*Update from Unraid's Plugins page/", $line)) {
            continue;
        }
        if (preg_match('/^#{1,2}\s+(.+)$/', $line, $h)) {
            $notes[$i]['sections'][] = ['title' => officeNotesPlain($h[1]), 'lines' => []];
            $sec = count($notes[$i]['sections']) - 1;
            continue;
        }
        if ($sec === null) {
            $notes[$i]['sections'][] = ['title' => '', 'lines' => []];        // a release without parts: its lines all the same
            $sec = count($notes[$i]['sections']) - 1;
        }
        $n = array_sum(array_map(fn ($s) => count($s['lines']), $notes[$i]['sections']));
        $last = count($notes[$i]['sections'][$sec]['lines']) - 1;
        if (preg_match('/^(\s*)[-*+]\s+(.+)$/', $line, $b)) {
            $t = officeNotesPlain($b[2]);
            if ($t !== '' && $n < OFFICE_NOTES_LINES) {
                $notes[$i]['sections'][$sec]['lines'][] = ['kind' => strlen(str_replace("\t", '  ', $b[1])) >= 2 ? 'sub' : 'item', 'text' => $t];
            }
        } elseif ($last >= 0 && preg_match('/^\s{2,}\S/', $line) && $notes[$i]['sections'][$sec]['lines'][$last]['kind'] !== 'text') {
            $was = $notes[$i]['sections'][$sec]['lines'][$last]['text'];       // a bullet's next line: the same bullet
            $notes[$i]['sections'][$sec]['lines'][$last]['text'] = officeNotesPlain($was . ' ' . trim($line));
        } else {
            $t = officeNotesPlain($line);
            if ($t !== '' && $n < OFFICE_NOTES_LINES) {
                $notes[$i]['sections'][$sec]['lines'][] = ['kind' => 'text', 'text' => $t];
            }
        }
    }
    foreach ($notes as $i => $r) {
        $notes[$i]['sections'] = array_values(array_filter($r['sections'], fn ($s) => $s['lines'] || $s['title'] !== ''));
    }
    $out['notes'] = $notes;
    return $out;
}

/**
 * What «The office» panel shows beside the version: the running release's day (only when the .plg on the flash is the
 * running version's — after a dev-sync or a half update it may be another's: then no day, never a wrong one) and the
 * last releases' notes. A missing or unreadable .plg: neither, no error.
 *
 * @return array{day: ?string, notes: list<array<string, mixed>>}
 */
function officeReleaseInfo(): array
{
    static $cache = [];
    $file = officePlgFile();
    $key = officePlgStamp();
    $GLOBALS['officePlgSeen'] = $key;           // the .plg this answer was read from (caretakerPlgFollow())
    if ($key === '' || !is_file($file)) {
        return ['day' => null, 'notes' => []];
    }
    if (!isset($cache[$key])) {
        $text = @file_get_contents($file, false, null, 0, OFFICE_NOTES_BYTES);
        $p = is_string($text) ? officeReleaseNotesParse($text) : ['plugin' => null, 'office' => null, 'notes' => []];
        $cache = [$key => [
            'day'   => $p['plugin'] !== null && $p['office'] === AGENT_VERSION ? officePluginDay($p['plugin']) : null,
            'notes' => $p['notes'],
        ]];
    }
    return $cache[$key];
}
