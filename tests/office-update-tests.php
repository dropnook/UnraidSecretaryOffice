<?php
declare(strict_types=1);

/*
 * «The office» panel at the Team Lead's (agent/lib/officeupdate.php): the running release's day and the last releases'
 * notes, read from the installed .plg on the flash (never GitHub).
 */

/**
 * 2026-12-06 (the owner: the release date beside the version, the last releases' notes behind one click):
 * officePluginDay(), officeReleaseNotesParse() on the real 1.98.0 .plg (tests/fixtures/office-notes/1.98.0.plg), an empty
 * block, no block, a release without parts, the repeated lines dropped, markers kept as plain text; officeReleaseInfo()
 * — a missing file, a .plg of another version (no day), the cache per file; the page builds text nodes only
 */
function testOfficeReleaseNotes(): void
{
    // the day from the plugin's version: with and without the second-release letter, nothing else
    same('notes: the day of 2026.12.05', '2026-12-05', officePluginDay('2026.12.05'));
    same('notes: the day of 2026.12.05a', '2026-12-05', officePluginDay('2026.12.05a'));
    same('notes: no day from odd versions', [null, null, null, null, null],
        array_map('officePluginDay', ['1.98.0', '2026.13.05', '2026.02.30', "2026.12.05\n", '2026.12.05ab']));

    // the real 1.98.0 .plg: eight releases newest first, each with its version, plugin version and day
    $plg = (string) file_get_contents(OFFICE_DIR . '/tests/fixtures/office-notes/1.98.0.plg');
    $p = officeReleaseNotesParse($plg);
    same('notes: the .plg\'s own versions', ['2026.12.05a', '1.98.0'], [$p['plugin'], $p['office']]);
    same('notes: the releases in the block, newest first',
        ['1.98.0', '1.97.3', '1.97.2', '1.97.1', '1.97.0', '1.96.1', '1.96.0', '1.95.8'], array_column($p['notes'], 'version'));
    same('notes: each release\'s day', ['2026-12-05', '2026-12-05', '2026-12-04', '2026-12-04', '2026-12-04', '2026-11-29', '2026-11-28', '2026-11-25'],
        array_column($p['notes'], 'day'));
    $first = $p['notes'][0];
    same('notes: 1.98.0\'s parts', ['New', 'Fixed'], array_column($first['sections'], 'title'));
    same('notes: 1.98.0\'s bullets', [2, 2], array_map(fn ($s) => count($s['lines']), $first['sections']));
    check('notes: a bullet as plain text, its XML entities decoded',
        $first['sections'][0]['lines'][0] === ['kind' => 'item', 'text' => 'Jack Streamer: after every real run, scheduled or started by hand, the disks it used or woke and parity go back to sleep once quiet for 30 s (on by default).']);
    $all = [];
    foreach ($p['notes'] as $r) {
        foreach ($r['sections'] as $s) {
            foreach ($s['lines'] as $l) {
                $all[] = $l['text'];
            }
        }
    }
    check('notes: the lines every release repeats are dropped',
        !preg_grep('/^Unraid Secretary Office \d|^Update from Unraid\'s Plugins page/', $all));
    $v196 = $p['notes'][6]['sections'][0]['lines'];
    same('notes: 1.96.0\'s list under a bullet', ['item', 'item', 'sub', 'sub', 'sub', 'item'], array_slice(array_column($v196, 'kind'), 0, 6));
    same('notes: «Changed» is a part too', ['Changed'], array_column($p['notes'][5]['sections'], 'title'));

    // an empty block, no block, no .plg text at all: no notes, never an error
    same('notes: an empty block', [], officeReleaseNotesParse("<!ENTITY version \"2026.12.05\">\n<CHANGES>\n\n</CHANGES>")['notes']);
    same('notes: no block', [], officeReleaseNotesParse('<!ENTITY version "2026.12.05">')['notes']);
    same('notes: nothing', ['plugin' => null, 'office' => null, 'notes' => []], officeReleaseNotesParse(''));

    // a release without parts (build.sh's default «Office x.y.z»), one without a plugin version, markers, an entity, a
    // continuation line, text before the first release (ignored), more than ten releases (the newest ten)
    $block = "before\n### 2.0.0 (2026.12.07)\n\nOffice 2.0.0\n- **bold** and `code` &amp; &lt;b&gt;\n  goes on\n"
        . "### 1.99.0\n\nUnraid Secretary Office 1.99.0\n\n## Fixed\n- one\n\nUpdate from Unraid's Plugins page. While a run is going, the update waits.\n";
    for ($i = 1; $i <= 12; $i++) {
        $block .= "### 1.90.$i (2026.11.3{$i})\n- n$i\n";
    }
    $q = officeReleaseNotesParse("<!ENTITY version \"2026.12.07\">\n<CHANGES>\n$block</CHANGES>");
    same('notes: at most ten releases', OFFICE_NOTES_MAX, count($q['notes']));
    same('notes: a release without parts: its lines under no title', [['title' => '', 'lines' => [
        ['kind' => 'text', 'text' => 'Office 2.0.0'], ['kind' => 'item', 'text' => 'bold and code & <b> goes on']]]], $q['notes'][0]['sections']);
    same('notes: a release without a plugin version: no day', ['1.99.0', null, null], [$q['notes'][1]['version'], $q['notes'][1]['plugin'], $q['notes'][1]['day']]);
    same('notes: … its part, the repeated lines gone', [['title' => 'Fixed', 'lines' => [['kind' => 'item', 'text' => 'one']]]], $q['notes'][1]['sections']);
    same('notes: a plugin version with an odd day: no day', [null], [$q['notes'][2]['day']]);

    // officeReleaseInfo(): the .plg on the flash (officePlgFile()); the day only when the .plg is the running version's
    $tmp = hardeningTmp('office-notes');
    $was = $GLOBALS['officePlgFile'] ?? null;
    try {
        $GLOBALS['officePlgFile'] = "$tmp/missing.plg";
        same('notes: no .plg: neither day nor notes', ['day' => null, 'notes' => []], officeReleaseInfo());
        $mine = "<!ENTITY version   \"2026.12.05a\">\n<!ENTITY office    \"" . AGENT_VERSION . "\">\n<CHANGES>\n### " . AGENT_VERSION
            . " (2026.12.05a)\n\n## New\n- x\n</CHANGES>\n";
        file_put_contents("$tmp/mine.plg", $mine);
        $GLOBALS['officePlgFile'] = "$tmp/mine.plg";
        $info = officeReleaseInfo();
        same('notes: the running version\'s .plg: its day and notes', ['2026-12-05', [AGENT_VERSION]], [$info['day'], array_column($info['notes'], 'version')]);
        file_put_contents("$tmp/other.plg", str_replace('"' . AGENT_VERSION . '"', '"0.0.1"', $mine));
        $GLOBALS['officePlgFile'] = "$tmp/other.plg";
        same('notes: another version\'s .plg (a dev-sync, a half update): its notes, no day', [null, 1], [officeReleaseInfo()['day'], count(officeReleaseInfo()['notes'])]);
        file_put_contents("$tmp/empty.plg", "<!ENTITY version \"2026.12.05\">\n<!ENTITY office \"" . AGENT_VERSION . "\">\n");
        $GLOBALS['officePlgFile'] = "$tmp/empty.plg";
        same('notes: a .plg without a block: only the day', ['day' => '2026-12-05', 'notes' => []], officeReleaseInfo());
        // the cache follows the file: a new .plg (an update) is read anew
        file_put_contents("$tmp/empty.plg", "<!ENTITY version \"2026.12.06b\">\n<!ENTITY office \"" . AGENT_VERSION . "\">\n<CHANGES>\n### 9.9.9\n- y\n</CHANGES>\n");
        touch("$tmp/empty.plg", time() + 5);
        same('notes: a changed .plg read anew', ['2026-12-06', ['9.9.9']], [officeReleaseInfo()['day'], array_column(officeReleaseInfo()['notes'], 'version')]);
        chmod("$tmp/empty.plg", 0);
        if (@file_get_contents("$tmp/empty.plg") === false) {           // root reads it anyway
            touch("$tmp/empty.plg", time() + 10);
            same('notes: an unreadable .plg: neither, no error', ['day' => null, 'notes' => []], officeReleaseInfo());
        }
        chmod("$tmp/empty.plg", 0600);
    } finally {
        if ($was === null) {
            unset($GLOBALS['officePlgFile']);
        } else {
            $GLOBALS['officePlgFile'] = $was;
        }
    }

    // the scan carries them; the page builds text nodes from the structure, never HTML
    $src = fn (string $f) => (string) file_get_contents(OFFICE_DIR . "/$f");
    check('notes: the Team Lead\'s scan carries the day and the notes',
        str_contains($src('agent/desks/caretaker.php'), "['day' => \$office['day'], 'notes' => \$office['notes']] = officeReleaseInfo();"));
    $js = $src('public/desks/caretaker/desk.js');
    $fn = substr($js, (int) strpos($js, 'function officeNotes('), 3000);
    check('notes: the page builds them as text (no innerHTML, no markup)', str_contains($fn, "el('li', '', l.text)") && !preg_match('/innerHTML|insertAdjacentHTML|outerHTML/', $fn));
    check('notes: never a call to GitHub for them', !str_contains(substr($src('agent/lib/officeupdate.php'), (int) strpos($src('agent/lib/officeupdate.php'), 'function officeReleaseNotesParse')), 'hostNet('));
}
