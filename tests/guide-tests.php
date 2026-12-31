<?php

declare(strict_types=1);

/*
 * The public backup guide (2.1.1): a quiet line at Mr. Backupsy's setup and at Mr. Restori's, found by the office's search.
 * One place for its address (src/bootstrap.php OFFICE_GUIDE_URLS), an ordinary link in a new window, nothing loaded from there.
 * How it looks and that the search jumps to it: tools/ui-clicks.mjs guideLines().
 */

const GUIDE_LANGS = ['de', 'en', 'fr', 'it', 'es'];

/** What the web side knows of it, in a process of its own: [the constant, what the page gets (officePageConfig())] */
function guideAddress(): array
{
    $tmp = hardeningTmp('guide-web');
    mkdir("$tmp/plugin/src", 0700, true);
    foreach (glob(OFFICE_DIR . '/src/*.php') ?: [] as $f) {
        copy($f, "$tmp/plugin/src/" . basename($f));
    }
    foreach (['assets', 'desks', 'lang'] as $d) {
        symlink(OFFICE_WEB . "/$d", "$tmp/plugin/$d");
    }
    mkdir("$tmp/data/office", 0700, true);
    mkdir("$tmp/run", 0700);
    $code = 'require ' . var_export("$tmp/plugin/src/bootstrap.php", true) . '; require_once ' . var_export("$tmp/plugin/src/page.php", true) . '; echo json_encode([OFFICE_GUIDE_URLS, officePageConfig()["guide_urls"] ?? null]);';
    $p = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['OFFICE_DATA_DIR' => "$tmp/data", 'OFFICE_RUN_DIR' => "$tmp/run", 'PATH' => getenv('PATH')]);
    $raw = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    proc_close($p);
    hardeningRm($tmp);
    $r = json_decode($raw, true);
    check('guide: the web side knows the address', is_array($r) && is_array($r[0] ?? null), $raw . $err);
    return is_array($r) && is_array($r[0] ?? null) ? $r : [[], null];
}

/** The address: only the constant knows it; the page gets it whole, a language of its own or the English one */
function testDeskGuideAddress(): void
{
    [$urls, $page] = guideAddress();
    if (!$urls) {
        return;
    }
    same('guide: German and English, the English one for every other language', ['de', 'en'], array_keys($urls));
    foreach ($urls as $lang => $url) {
        check("guide ($lang): https, a folder, no question and no anchor of its own", (bool) preg_match('#^https://[a-z.]+/(?:[a-z]+/)*backup/$#D', $url), $url);
    }
    same('guide: the page gets it', $urls, $page);
    // nowhere else in what is shipped: neither the address nor its host
    $host = (string) parse_url($urls['en'], PHP_URL_HOST);
    $elsewhere = [];
    foreach (['src', 'agent', 'public'] as $top) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OFFICE_DIR . "/$top", FilesystemIterator::SKIP_DOTS)) as $f) {
            if (preg_match('/\.(php|js|css|json|html|sh)$/D', $f->getFilename()) && preg_match('~' . preg_quote($host, '~') . '/(?:\w+/)?backup~', (string) file_get_contents($f->getPathname()))) {
                $elsewhere[] = substr($f->getPathname(), strlen(OFFICE_DIR) + 1);
            }
        }
    }
    same('guide: the address stands in one file only', ['src/bootstrap.php'], $elsewhere);
}

/** The line itself and the search, per language: core.js and the desks under node (tests/guideline.js) */
function testSearchGuide(): void
{
    $node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_executable('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
    if ($node === '') {
        check('guide: node is missing here - the page skipped', true);
        return;
    }
    [$urls] = guideAddress();
    if (!$urls) {
        return;
    }
    $tmp = hardeningTmp('guide');
    $desks = array_map(fn (string $f): string => basename(dirname($f)), glob(OFFICE_WEB . '/desks/*/desk.json') ?: []);
    sort($desks);
    $strings = $words = [];
    foreach (GUIDE_LANGS as $lang) {
        $strings[$lang] = langFile(OFFICE_WEB . "/lang/$lang.json");
        foreach ($desks as $d) {
            foreach (langFile(OFFICE_WEB . "/desks/$d/lang/$lang.json") as $k => $v) {
                $strings[$lang]["$d.$k"] = $v;
            }
        }
    }
    foreach (['' => OFFICE_WEB . '/assets/places.json'] + array_combine($desks, array_map(fn (string $d): string => OFFICE_WEB . "/desks/$d/places.json", $desks)) as $d => $file) {
        foreach (json_decode((string) file_get_contents($file), true)['keys'] ?? [] as $k) {
            foreach (GUIDE_LANGS as $lang) {
                $w = $strings[$lang][$d === '' ? $k : "$d.$k"] ?? null;
                if (is_string($w)) {
                    $words[$d === '' ? $k : "$d.$k"][$lang] = $w;
                }
            }
        }
    }
    // what someone types who looks for it: the guide in the own language, the rule, the attack - and the guide by its whole name, which is Mr. Backupsy's line
    $queries = ['de' => ['Anleitung', '3-2-1', 'Ransomware'], 'en' => ['guide', '3-2-1', 'ransomware'], 'fr' => ['guide', '3-2-1', 'ransomware', 'rançongiciel'], 'it' => ['guida', '3-2-1', 'ransomware'], 'es' => ['guía', 'guia', '3-2-1', 'ransomware']];
    $names = ['de' => 'Backup-Anleitung', 'en' => 'backup guide', 'fr' => 'guide de sauvegarde', 'it' => 'guida ai backup', 'es' => 'guía de copias de seguridad'];
    file_put_contents("$tmp/in.json", json_encode(['config' => ['desks' => array_map(fn (string $d): array => ['id' => $d, 'hired' => true, 'order' => 1], $desks), 'languages' => array_map(fn (string $c): array => ['code' => $c], GUIDE_LANGS),
        'base' => '', 'staff_order' => [], 'stamp' => 1, 'version' => 'test', 'guide_urls' => $urls], 'strings' => $strings, 'words' => $words, 'queries' => array_merge_recursive($queries, array_map(fn (string $q): array => [$q], $names))]));
    $raw = (string) shell_exec(implode(' ', array_map('escapeshellarg', [$node, OFFICE_DIR . '/tests/guideline.js', OFFICE_WEB . '/assets/core.js', OFFICE_WEB . '/desks', "$tmp/in.json"])) . ' 2>&1');
    hardeningRm($tmp);
    $r = json_decode($raw, true);
    if (!is_array($r) || isset($r['error'])) {
        check('guide: the page ran under node', false, $raw);
        return;
    }
    foreach (GUIDE_LANGS as $lang) {
        $url = $urls[$lang] ?? $urls['en'];
        [$plain, $chapter] = $r['lines'][$lang];
        $link = $strings[$lang]['common.guide_link'];
        same("guide ($lang): a line of text with one link - its page, a new window that knows nothing of this one, the arrow not read out", ['tag' => 'p', 'text' => "Why? $link ↗", 'kids' => 1, 'href' => $url, 'target' => '_blank',
            'rel' => 'noopener noreferrer', 'link' => $link, 'arrow' => [[' ↗', 'true']]], $plain);
        same("guide ($lang): … at a chapter", "$url#k7", $chapter['href']);
        foreach ($queries[$lang] as $q) {
            $hits = array_column($r['found'][$lang][$q], null, 0);
            same("guide ($lang): «{$q}» finds both lines, each on its page", [['backup:guide.find', '#/backup/setup', 'guide'], ['restore:guide.find', '#/restore', 'guide']], [$hits['backup:guide.find'] ?? null, $hits['restore:guide.find'] ?? null]);
        }
        same("guide ($lang): «{$names[$lang]}»: Mr. Backupsy's first", 'backup:guide.find', $r['found'][$lang][$names[$lang]][0][0] ?? null);
        $first = array_slice(array_column($r['found'][$lang]['3-2-1'], 0), 0, 2);
        sort($first);
        same("guide ($lang): «3-2-1»: these two in front", ['backup:guide.find', 'restore:guide.find'], $first);
        // the Consultant's own guide «Ransomware protection» may stand before them
        $first = array_diff(array_slice(array_column($r['found'][$lang][$lang === 'de' ? 'Ransomware' : 'ransomware'], 0), 0, 3), ['advisor:lock.title']);
        sort($first);
        same("guide ($lang): «ransomware»: these two in front, beside the Consultant's guide", ['backup:guide.find', 'restore:guide.find'], $first);
    }
    same('guide: the office asks nothing of it', [], array_values(array_filter($r['asked'], fn (string $u): bool => !str_starts_with($u, 'api.php?'))));
    // a language without a page of its own says before the click that it is in English
    $says = ['fr' => 'en anglais', 'it' => 'in inglese', 'es' => 'en inglés'];
    same('guide: the languages without a page of their own', array_keys($says), array_values(array_diff(GUIDE_LANGS, array_keys($urls))));
    foreach ($says as $lang => $w) {
        check("guide ($lang): the link says that it is in English", str_contains($strings[$lang]['common.guide_link'], "($w)"), $strings[$lang]['common.guide_link']);
    }
}
