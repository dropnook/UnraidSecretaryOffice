#!/usr/bin/env node
// The zone editor's heat sources (public/desks/fanboy/desk.js zoneSources(), 2026-11-20) in the office's test harness
// (tests/ui/harness.mjs) with the invented demo state tests/ui/demo/fanboy-uxmany.json (70 heat sources; the disk cage
// takes 28, the case NVMe and RAM — RAM on a curve of its own —, «Zone 3» has nothing yet), in a headless Chrome with a
// throwaway profile. Checks, then pictures:
//   - every kind is a block of its own, folded to one line while the zone has sources; each chosen kind's line says how
//     many, the warmest of the chosen ones as the state has it (a sleeping disk never the warmest, never a temperature),
//     how many sleep, the curve it follows in the curve cards' words; a kind without a choice says so, quietly;
//   - the line's control unfolds that kind's chips in place (aria-expanded, aria-controls) and folds them again; what is
//     open stays open when the page draws itself anew (a chip clicked: the zone changes and the page redraws);
//   - with several kinds the line's curve word brings that kind's card in front; a zone without any source is open,
//     with the line that it needs one, and stays open while the first are chosen;
//   - «All» / «None» per kind: the draft only, count and curve card follow, a source may be in several zones;
//   - the curve card: a goal per kind, a preset only shown (no handles, no fields; beside its goal «Customise this curve»,
//     which makes it his own in place, the chart where it was), his own curve kept; under 100 % where «Quiet» reaches it: a calm line;
//   - no horizontal scroll at 375 px, no console or page error.
// Dev-only.
//
//   node tools/fanboy/zones.mjs [--out <folder>] [--no-shots] [-v]
// Pictures: <out>/zone-sources-<scene>-<theme>-<lang>-<width>.png. Exit 1 on a failed check, 3: playwright-core or Chrome missing.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.resolve(HERE, '..', '..');
const require = createRequire(import.meta.url);
const args = process.argv.slice(2);
const opt = { out: path.join(process.env.USO_SHOTS || path.join(os.homedir(), 'uso-shots'), 'fanboy-zones'), shots: true, v: false };
for (let i = 0; i < args.length; i++) {
  const a = args[i];
  if (a === '--out') opt.out = path.resolve(args[++i]);
  else if (a === '--no-shots') opt.shots = false;
  else if (a === '-v') opt.v = true;
  else { console.log(`fanboy zones: unknown argument ${a}`); process.exit(2); }
}
function findPlaywright() {
  const tries = [process.env.USO_PLAYWRIGHT, 'playwright-core'];
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try { for (const d of fs.readdirSync(npx)) tries.push(path.join(npx, d, 'node_modules', 'playwright-core')); } catch (e) { /* no npx cache */ }
  for (const t of tries.filter(Boolean)) { try { return require(t); } catch (e) { /* the next */ } }
  return null;
}
const pw = findPlaywright();
if (!pw || !pw.chromium) { console.log('fanboy zones: playwright-core not found (USO_PLAYWRIGHT=<folder>) - not run'); process.exit(3); }
const chrome = [process.env.USO_CHROME, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/usr/bin/google-chrome', '/usr/bin/chromium']
  .find((p) => p && fs.existsSync(p));
if (!chrome) { console.log('fanboy zones: no Chrome found (USO_CHROME=<binary>) - not run'); process.exit(3); }

const { startHarness, DEMO_NAMES_EN } = await import(path.join(REPO, 'tests', 'ui', 'harness.mjs'));
const STATE = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'fanboy-uxmany.json'), 'utf8'));
const lang = (code) => JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'fanboy', 'lang', `${code}.json`), 'utf8'));
const EN = lang('en');
const failed = [];
const check = (what, ok, detail) => { if (!ok) failed.push(`${what}${detail ? ` — ${detail}` : ''}`); else if (opt.v) console.log(`ok  ${what}`); };

const browser = await pw.chromium.launch({ executablePath: chrome, headless: true, args: ['--no-first-run'] });
/** The zones step of the setup with the big demo state, the zone given picked */
async function open(c, zone) {
  const h = await startHarness({ demo: true, alias: { fanboy: 'fanboy-uxmany' }, names: c.lang === 'de' ? null : DEMO_NAMES_EN });
  const ctx = await browser.newContext({ viewport: { width: c.width, height: 1000 }, deviceScaleFactor: 2, isMobile: c.width < 768, hasTouch: c.width < 768,
    colorScheme: c.theme === 'white' ? 'light' : 'dark' });
  await ctx.addInitScript((l) => { try { localStorage.setItem('office.lang', l); localStorage.removeItem('office.theme'); } catch (e) { /* none */ } }, c.lang);
  const page = await ctx.newPage();
  const errors = [];
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
  page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto(`${h.url}?theme=${c.theme}#/fanboy/setup/zones`, { waitUntil: 'load' });
  await page.waitForSelector('#sso .fb-zone-side .fb-item', { timeout: 15000 });
  if (zone) { await page.click(`#sso .fb-zone-side .fb-item[data-row="${zone}"]`); await page.waitForTimeout(300); }
  await page.waitForSelector('#sso .fb-sources');
  await page.evaluate(async () => { await document.fonts.ready; });
  return { h, ctx, page, errors };
}
const blocks = (page) => page.evaluate(() => [...document.querySelectorAll('#sso .fb-sources .fb-src-block')].map((b) => {
  const t = b.querySelector('.fb-src-toggle');
  const chips = b.querySelector('.fb-src-chips');
  return { kind: b.dataset.kind, has: b.classList.contains('fb-src-has'), expanded: t.getAttribute('aria-expanded'), controls: t.getAttribute('aria-controls') === chips.id,
    hidden: chips.hidden, sum: b.querySelector('.fb-src-sum').textContent, nums: b.querySelector('.fb-src-sum').dataset.nums || '',
    curve: (b.querySelector('.fb-src-curve, .fb-src-curve-text') || {}).textContent || null, link: !!b.querySelector('button.fb-src-curve'), chips: chips.querySelectorAll('.fb-src').length,
    on: chips.querySelectorAll('.fb-src.on').length };
}));
const wide = (page) => page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);

try {
  // ---------------------------------------------------------------------------------------------- the checks (en, 1440)
  {
    const c = { theme: 'black', lang: 'en', width: 1440 };
    const { h, ctx, page, errors } = await open(c, 'disks');
    let b = await blocks(page);
    const disk = b.find((x) => x.kind === 'disk');
    const zone = STATE.setup.zones.find((z) => z.id === 'disks');
    const chosen = STATE.setup.sources.filter((s) => zone.sources.some((x) => x.id === s.id));
    const warm = chosen.filter((s) => typeof s.c === 'number').sort((a, b2) => b2.c - a.c)[0];
    const sleeping = chosen.filter((s) => s.c === null && s.asleep).length;
    check('the disk cage: every kind a block, all folded (the zone has sources)', b.length >= 8 && b.every((x) => x.hidden && x.expanded === 'false' && x.controls), JSON.stringify(b.map((x) => [x.kind, x.hidden])));
    check('… the disk line: how many, the warmest as the state has it, how many sleep — no temperature for a sleeping one',
      disk && disk.sum.startsWith(`${chosen.length} chosen`) && disk.sum.includes(`Disk ${warm.id.replace('disk', '')} at ${warm.c} °C`) && disk.sum.endsWith(`${sleeping} asleep`)
      && JSON.parse(disk.nums)[0].v === warm.c, JSON.stringify(disk));
    check('… one kind: its goal as a word (Normal), no link', disk && disk.curve === EN['preset.normal'] && !disk.link, JSON.stringify(disk));
    const cpu = b.find((x) => x.kind === 'cpu');
    const nCpu = STATE.setup.sources.filter((s) => s.kind === 'cpu').length;
    check('… a kind without a choice: quiet, how many there are, no curve word', cpu && !cpu.has && cpu.sum === `none chosen · ${nCpu} here` && cpu.curve === null, JSON.stringify(cpu));
    const unas = b.find((x) => x.kind === 'unassigned');
    check('… the unassigned disks a block of their own', !!unas && unas.chips === 2, JSON.stringify(unas));
    // unfold the disks: the chips there, the line says «Hide», nothing else opens
    await page.click('#sso .fb-src-block[data-kind="disk"] .fb-src-toggle');
    b = await blocks(page);
    const d2 = b.find((x) => x.kind === 'disk');
    check('the disk line clicked: its chips in place (aria-expanded), the others stay folded', d2.expanded === 'true' && !d2.hidden && d2.chips === STATE.setup.sources.filter((s) => s.kind === 'disk' && !s.group).length
      && d2.on === chosen.length && b.filter((x) => x.kind !== 'disk').every((x) => x.hidden), JSON.stringify(d2));
    check('… its control says it folds again', (await page.textContent('#sso .fb-src-block[data-kind="disk"] .fb-src-act')) === EN['zones.src_hide'], '');
    // a chip clicked: the zone changes, the page draws itself anew — the disks stay open, one fewer chosen
    await page.click('#sso .fb-src-block[data-kind="disk"] .fb-src.on');
    await page.waitForTimeout(300);
    b = await blocks(page);
    const d3 = b.find((x) => x.kind === 'disk');
    check('a chip taken out: the page drew anew, the disks still open, one fewer chosen', !d3.hidden && d3.expanded === 'true' && d3.sum.startsWith(`${chosen.length - 1} chosen`), JSON.stringify(d3));
    await page.click('#sso .fb-src-block[data-kind="disk"] .fb-src-toggle');
    check('… folded again by its line', (await blocks(page)).find((x) => x.kind === 'disk').hidden, '');
    check('no error, no horizontal scroll', !errors.length && !(await wide(page)), errors.join(' | '));
    await ctx.close();
    if (h.close) await h.close();
  }
  {
    // the case: NVMe follows the zone, RAM its own curve — the words, the link to the card
    const c = { theme: 'black', lang: 'en', width: 1440 };
    const { h, ctx, page, errors } = await open(c, 'case');
    const b = await blocks(page);
    const nvme = b.find((x) => x.kind === 'nvme');
    const ram = b.find((x) => x.kind === 'ram');
    check('the case: each kind\'s goal in words (an earlier set-up\'s own zone curve: «Own curve» for both) — links (several kinds)', nvme && ram && nvme.curve === EN['curve.own'] && ram.curve === EN['curve.own'] && nvme.link && ram.link,
      JSON.stringify([nvme, ram]));
    await page.click('#sso .fb-src-block[data-kind="ram"] .fb-src-curve');
    await page.waitForTimeout(400);
    const front = await page.evaluate(() => {
      const b2 = document.querySelector('#sso .fb-curve-part .fb-kindpick[aria-pressed="true"]');
      const r = b2 && b2.getBoundingClientRect();
      return { kind: b2 && b2.dataset.kind, focused: document.activeElement === b2, seen: !!r && r.top >= 0 && r.bottom <= window.innerHeight };
    });
    check('… RAM\'s word clicked: RAM\'s card in front, in view, focused', front.kind === 'ram' && front.seen && front.focused, JSON.stringify(front));
    check('… no error', !errors.length, errors.join(' | '));
    await ctx.close();
    if (h.close) await h.close();
  }
  {
    // a zone without any source: open, the line that it needs one; the first chosen — still open
    const c = { theme: 'black', lang: 'en', width: 375 };
    const { h, ctx, page, errors } = await open(c, 'zone3');
    let b = await blocks(page);
    check('Zone 3 (nothing yet): every kind open, the line that it needs a source', b.length >= 8 && b.every((x) => !x.hidden && x.expanded === 'true')
      && (await page.textContent('#sso .fb-src-first')) === EN['zones.sources_first'], JSON.stringify(b.map((x) => [x.kind, x.hidden])));
    await page.click('#sso .fb-src-block[data-kind="cpu"] .fb-src');
    await page.waitForTimeout(300);
    b = await blocks(page);
    check('… the first source chosen: still all open, the CPU line says one chosen, the line gone', b.every((x) => !x.hidden) && b.find((x) => x.kind === 'cpu').sum.startsWith('1 chosen')
      && !(await page.$('#sso .fb-src-first')), JSON.stringify(b.find((x) => x.kind === 'cpu')));
    check('… 375 px: no horizontal scroll, no error', !(await wide(page)) && !errors.length, errors.join(' | '));
    await ctx.close();
    if (h.close) await h.close();
  }

  // ------------------------------------------------------------------------------------------------------- pictures
  if (opt.shots) {
    fs.mkdirSync(opt.out, { recursive: true });
    for (const theme of ['black', 'white']) for (const code of ['de', 'en']) for (const width of [1440, 375]) {
      for (const [scene, zone, unfold] of [['folded', 'disks', null], ['unfolded', 'disks', 'disk'], ['new-zone', 'zone3', null]]) {
        const { h, ctx, page, errors } = await open({ theme, lang: code, width }, zone);
        if (unfold) { await page.click(`#sso .fb-src-block[data-kind="${unfold}"] .fb-src-toggle`); await page.waitForTimeout(200); }
        const card = await page.$('#sso .fb-zone');
        const out = path.join(opt.out, `zone-sources-${scene}-${theme}-${code}-${width}.png`);
        await card.screenshot({ path: out });
        if (errors.length || await wide(page)) failed.push(`${path.basename(out)}: ${errors.join(' | ') || 'horizontal scroll'}`);
        await ctx.close();
        if (h.close) await h.close();
      }
    }
  }
  // ------------------------------------------- «All» / «None» per kind (2026-11-20, the owner: «alle ein/aus funktion fehlt»)
  {
    const c = { theme: 'black', lang: 'en', width: 1440 };
    const { h, ctx, page, errors } = await open(c, 'zone3');
    const disk = '#sso .fb-sources .fb-src-block[data-kind="disk"]';
    const look = () => page.evaluate((sel) => {
      const b = document.querySelector(sel);
      return { on: b.querySelectorAll('.fb-src.on').length, all: b.querySelectorAll('.fb-src').length, sum: b.querySelector('.fb-src-sum').textContent,
        allOff: b.querySelector('.fb-src-all').disabled, noneOff: b.querySelector('.fb-src-nothing').disabled,
        card: [...document.querySelectorAll('#sso .fb-curve-part[data-zone="zone3"] .fb-row-fields label, #sso .fb-curve-part[data-zone="zone3"] .fb-row-fields .label')].map((x) => x.textContent).join('|') };
    }, disk);
    let k = await look();
    const n = k.all;
    check('all/none: «Zone 3» without sources — the disks\' «All» there, «None» greyed (nothing chosen)', !k.allOff && k.noneOff && k.on === 0 && n > 28, JSON.stringify(k));
    await page.click(`${disk} .fb-src-all`);
    await page.waitForTimeout(400);
    k = await look();
    check('all/none: «All» — every disk in the zone, the line counts them, «All» greyed now, the curve card for Disk there',
      k.on === n && k.sum.startsWith(EN['zones.src_chosen'].other.replace('{n}', String(n))) && k.allOff && !k.noneOff
      && !!(await page.$('#sso .fb-curve-part[data-zone="zone3"]')), JSON.stringify(k));
    await page.click(`${disk} .fb-src-nothing`);
    await page.waitForTimeout(400);
    k = await look();
    check('all/none: «None» — every disk out again, the zone back to «choose a source»', k.on === 0 && !k.allOff && k.noneOff && !!(await page.$('#sso .fb-src-first')), JSON.stringify(k));
    await page.click(`${disk} .fb-src-all`);
    await page.waitForTimeout(400);
    // 2026-11-20: «Zone 3» has no fan yet — its row says so, «Save» waits and says for which zone (never the agent's refusal)
    const held = await page.evaluate((save) => {
      const btnS = [...document.querySelectorAll('#sso .fb-next .btn:not(.plain)')].find((b) => b.textContent.includes(save));
      const row = document.querySelector('#sso .fb-zone-side .fb-item[data-row="zone3"] .fb-item-label span');
      return [btnS ? btnS.disabled : null, (document.querySelector('#sso .fb-zones-held') || {}).textContent || '', row ? row.textContent : ''];
    }, EN['zones.save']);
    const wantHeld = EN['zones.save_held'].replace('{zone}', 'Zone 3').replace('{why}', EN['zones.hold_no_fan']);
    check('zones held: «Zone 3» without a fan — its row says «no fan yet», «Save» waits and names the zone', JSON.stringify(held) === JSON.stringify([true, wantHeld, EN['zones.hold_no_fan']]), JSON.stringify(held));
    // 2026-11-29 (the owner on nostromo: the line sat far left under the bar): right above the buttons, right-aligned
    const place = await page.evaluate((save) => {
      const w = document.querySelector('#sso .fb-next .fb-next-side .fb-zones-held');
      const btnS = [...document.querySelectorAll('#sso .fb-next .btn:not(.plain)')].find((b) => b.textContent.includes(save));
      const acts = btnS && btnS.closest('.fb-next-acts');
      if (!w || !acts) return null;
      const [r, a] = [w.getBoundingClientRect(), acts.getBoundingClientRect()];
      return { above: r.bottom <= a.top + 1, right: Math.abs(r.right - a.right) <= 2, align: getComputedStyle(w).textAlign };
    }, EN['zones.save']);
    check('zones held: … the line right above the buttons, in the bar, right-aligned with them', !!place && place.above && place.right && place.align === 'right', JSON.stringify(place));
    // a fan for it: the case's second one moved over (its card's «move» list)
    await page.click('#sso .fb-zone-side .fb-item[data-row="case"]');
    await page.waitForTimeout(300);
    await page.selectOption('#sso .fb-zone-fan:nth-child(2) select', '2');
    await page.waitForTimeout(400);
    check('zones held: … a fan moved in — «Save» free again, no line', await page.evaluate(() => !document.querySelector('#sso .fb-zones-held')), '');
    await page.click(`#sso .fb-next .btn:not(.plain):has-text("${EN['zones.save']}")`);
    await page.waitForTimeout(800);
    const sent = h.posts.filter((x) => x.action === 'fanboy.zones_save').pop();
    const ids = (zid) => ((sent && sent.data.zones.find((z) => z.id === zid)) || { sources: [] }).sources.filter((x) => /^disk|^parity/.test(x.id)).length;
    check('all/none: «Save» — the disks in «Zone 3» and still in the disk cage (a source may be in several zones)', ids('zone3') === n && ids('disks') === 28, JSON.stringify([ids('zone3'), ids('disks')]));
    await page.click('#sso .fb-zone-side .fb-item[data-row="disks"]');
    await page.waitForTimeout(300);
    const cage = await page.evaluate((sel) => { const b = document.querySelector(sel); const t = b.querySelector('.fb-src-toggle'); if (t.getAttribute('aria-expanded') !== 'true') t.click(); return [b.querySelectorAll('.fb-src.on').length, b.querySelector('.fb-src-all').disabled, b.querySelector('.fb-src-nothing').disabled]; }, disk);
    check('all/none: the disk cage (28 of them chosen) — both there', JSON.stringify(cage) === '[28,false,false]', JSON.stringify(cage));
    check('all/none: no error', !errors.length, errors.join(' | '));
    await ctx.close();
    if (h.close) await h.close();
  }
  // ------------------------------------------- a zone without a fan: what is true and the way to one (2026-11-29, the owner)
  {
    const c = { theme: 'black', lang: 'en', width: 1440 };
    const { h, ctx, page, errors } = await open(c, 'zone3');
    const line = () => page.evaluate(() => (document.querySelector('#sso .fb-zone .fb-zone-nofan') || {}).textContent || '');
    const fill = (k, v) => Object.entries(v).reduce((x, [n, w]) => x.replaceAll(`{${n}}`, w), typeof k === 'string' ? k : k.other);
    const taken = fill(EN['zones.no_fan_taken'], { zone: 'Zone 3', remove: EN['zones.remove'], save: EN['zones.save'] });
    check('no fan: every fan in another zone — said, how to move one here (its zone\'s choice «Zone 3»), «Remove» if not needed, «Save zones» waits', (await line()) === taken, await line());
    // the case removed: its two fans are in no zone now — «Zone 3» says two are free and «Add a fan…» brings one
    await page.click('#sso .fb-zone-side .fb-item[data-row="case"]');
    await page.waitForTimeout(300);
    await page.click(`#sso .fb-zone-head .btn.plain:has-text("${EN['zones.remove']}")`);
    await page.waitForTimeout(400);
    await page.click('#sso .fb-zone-side .fb-item[data-row="zone3"]');
    await page.waitForTimeout(300);
    const free = fill(EN['zones.no_fan_free'], { n: '2', add: EN['zones.add_fan'] });
    check('no fan: two fans in no zone — «2 fans are in no zone», «Add a fan…» above it', (await line()) === free
      && await page.evaluate(() => { const l = document.querySelector('#sso .fb-zone .fb-zone-nofan'); const s = l && l.previousElementSibling; return !!s && s.tagName === 'SELECT'; }), await line());
    // no fan of his found at all: the step says so and leads to «Test and assign» (no zone card to speak of)
    const none = JSON.parse(JSON.stringify(STATE));
    none.setup.fans.forEach((f) => { f.found = 'empty'; f.role = null; });
    none.setup.zones = [];
    none.time = Math.floor(Date.now() / 1000) + 60;        // newer than what the page has seen
    h.setState('fanboy', none);
    await page.goto(`${h.url}?theme=black#/fanboy/setup/zones`, { waitUntil: 'load' });
    await page.waitForTimeout(800);
    const step = await page.evaluate(() => [...document.querySelectorAll('#sso .fb-step-body > p')].map((x) => x.textContent).join('|'));
    check('no fan: none found at all — the step says so and where fans are found', step.includes(EN['zones.no_fans']), step);
    check('no fan: no error', !errors.length, errors.join(' | '));
    await ctx.close();
    if (h.close) await h.close();
  }
  // ------------------------------------------- the curve card: a goal per kind (2026-11-20, the owner's A, B and his own curve)
  {
    const c = { theme: 'black', lang: 'en', width: 1440 };
    const { h, ctx, page, errors } = await open(c, 'disks');
    const part = '#sso .fb-curve-part[data-zone="disks"]';
    const card = () => page.evaluate((sel) => {
      const b = document.querySelector(sel);
      const inputs = [...b.querySelectorAll('.fan-curve-field input')];
      // a preset has no fields: its points are the labels beside its dots («45 °C · 0 %»)
      const labels = [...b.querySelectorAll('.fan-curve-label text')].flatMap((t) => (t.textContent.match(/\d+(?:\.\d+)?/g) || []).map(Number));
      const mine = b.querySelector('.fb-curve-mine');
      return { goal: b.querySelector('.fb-row-fields select').value, pts: inputs.length ? inputs.map((i) => Number(i.value)) : labels, fields: inputs.length,
        handles: b.querySelectorAll('.fan-curve-pt').length, dots: b.querySelectorAll('.fan-curve-fix').length, adds: b.querySelectorAll('.fan-curve-add').length,
        mine: mine ? mine.textContent : '', grab: b.querySelector('.fan-curve-pt') ? getComputedStyle(b.querySelector('.fan-curve-pt')).cursor : '', ro: inputs.some((i) => i.readOnly),
        wheel: !!b.querySelector('.fan-curve .fan-wheel'), read: (b.querySelector('.fan-curve-read') || {}).textContent || '', hint: (b.querySelector('.fb-curve-hint') || {}).textContent || '',
        width: inputs.length ? Math.round(inputs[0].getBoundingClientRect().width) : 0, off: (b.querySelector('.fb-never-off') || {}).textContent || '', under: (b.querySelector('.fb-curve-under') || {}).textContent || '' };
    }, part);
    const goal = async (v) => { await page.selectOption(`${part} .fb-row-fields select >> nth=0`, v); await page.waitForTimeout(300); };
    let k = await card();
    // 2026-11-29 (a forum user on 1.96.0 dragged a preset's points and typed into its locked fields): only shown
    check('curve card: Normal — the disk\'s own (40 °C 0 %, 50 °C 100 %) only shown: two plain dots, no handle, no field, no «+»; beside the goal «Customise this curve», the fixed line under it; no wheel, the reading a line',
      k.goal === 'normal' && JSON.stringify(k.pts) === '[40,0,50,100]' && k.dots === 2 && !k.handles && !k.fields && !k.adds && k.mine === EN['curve.customise']
      && k.hint === EN['curve.locked'] && !k.wheel && /°C/.test(k.read), JSON.stringify(k));
    check('curve card: … a fan that may not stand — «never off despite 0 %» said at the curve', k.off.startsWith(EN['curve.never_off_one'].split(':')[0]), k.off);
    // his sequence: Leise — a drag — Normal — Leise
    await goal('quiet');
    const before = (await card()).pts;
    const dot = await page.$(`${part} .fan-curve-fix`);
    const bb = dot && await dot.boundingBox();
    if (bb) {
      await page.mouse.move(bb.x + bb.width / 2, bb.y + bb.height / 2); await page.mouse.down(); await page.mouse.move(bb.x + 60, bb.y + 40, { steps: 5 }); await page.mouse.up();
      await page.mouse.dblclick(bb.x + 40, bb.y - 20);
    }
    await page.waitForTimeout(300);
    k = await card();
    check('curve card: Leise — 45 °C 0 %, 55 °C 100 %; a drag on its dot and a double click on its line change nothing', !!bb && JSON.stringify(before) === '[45,0,55,100]' && JSON.stringify(k.pts) === JSON.stringify(before) && k.goal === 'quiet' && k.dots === 2, JSON.stringify([before, k]));
    await goal('normal');
    await goal('quiet');
    k = await card();
    check('curve card: … Normal, then Leise again — exactly Leise\'s curve', k.goal === 'quiet' && JSON.stringify(k.pts) === '[45,0,55,100]', JSON.stringify(k));
    // his own curve: from the curve shown («Customise this curve»), typed, kept through a preset, back as it was (the select)
    const chartTop = () => page.evaluate((sel) => { const x = document.querySelector(sel + ' .fan-curve'); return x ? Math.round(x.getBoundingClientRect().top) : null; }, part);
    await (await page.$(`${part} .fb-curve-mine`)).scrollIntoViewIfNeeded();
    const topBefore = await chartTop();
    await page.click(`${part} .fb-curve-mine`);
    await page.waitForTimeout(300);
    k = await card();
    const topAfter = await chartTop();
    check('curve card: «Customise this curve» — «Own curve» chosen, four points on the curve shown (Leise: 45, 48, 52, 55 °C), handles and fields free at once, «Point 1 … 4», the button gone',
      k.goal === 'own' && JSON.stringify(k.pts) === '[45,0,48,30,52,70,55,100]' && !k.ro && k.fields === 8 && k.handles === 4 && !k.dots && k.adds === 1 && k.grab === 'grab' && !k.mine
      && k.hint === EN['zones.curve_sub'] && k.width < 80 && (await page.$$(`${part} .fan-curve-field`)).length === 4, JSON.stringify(k));
    check('curve card: … the chart stays where it was on the screen, the goal\'s select has the focus', topBefore !== null && Math.abs(topAfter - topBefore) <= 2
      && await page.evaluate((sel) => document.activeElement === document.querySelector(sel + ' .fb-curve-goal select'), part), JSON.stringify([topBefore, topAfter]));
    // 2026-11-20 (the owner: «beim klicken kriegt es einen … rand»): a click on the chart or a point never focuses or frames it
    const plot = await page.$(`${part} .fan-curve svg`);
    const pb = plot && await plot.boundingBox();
    if (pb) await page.mouse.click(pb.x + pb.width * 0.6, pb.y + pb.height * 0.3);
    const dotB = await (await page.$(`${part} .fan-curve-pt`)).boundingBox();
    await page.mouse.click(dotB.x + dotB.width / 2, dotB.y + dotB.height / 2);
    await page.waitForTimeout(200);
    const foc = await page.evaluate((sel) => { const a = document.activeElement; const c = document.querySelector(sel + ' .fan-curve'); const svg = c.querySelector('svg');
      return [!!(a && c.contains(a) && a.tagName !== 'INPUT'), getComputedStyle(svg).outlineStyle, svg.hasAttribute('tabindex'), [...c.querySelectorAll('.fan-curve-pt')].some((g) => g.hasAttribute('tabindex'))]; }, part);
    check('curve card: a click on the chart and on a point — nothing in the chart takes focus, no frame, no tabindex', JSON.stringify(foc) === '[false,"none",false,false]', JSON.stringify(foc));
    // 2026-11-20 (the coordinator on his server: a typed 40 % shown as 30 without a word) and 2026-11-21 (curve-push: a
    // point pushes the others along, only the chart's edge holds it): what a typed number did is said under the fields
    const typeIn = async (axis, nth, value) => { const f = `${part} .fan-curve-field input[data-axis="${axis}"] >> nth=${nth}`; await page.fill(f, String(value)); await page.press(f, 'Tab'); await page.waitForTimeout(400); };
    const noteNow = () => page.evaluate((sel) => { const n = document.querySelector(sel + ' .fan-curve-note'); return n && !n.hidden ? n.textContent : ''; }, part);
    const fieldsNow = () => page.evaluate((sel) => [...document.querySelectorAll(sel + ' .fan-curve-field input')].map((i) => Number(i.value)), part);
    await typeIn('v', 0, 40);
    const v40 = [await fieldsNow(), await noteNow()];
    const wantV = EN['curve.pushed_one'].replace('{i}', '1').replace('{list}', '2');
    check('curve note: 40 % typed into point 1 (point 2 at 30 %) — point 2 pushed up to 40 %, said under the fields', v40[0][1] === 40 && v40[0][3] === 40 && v40[1] === wantV, JSON.stringify([v40, wantV]));
    await typeIn('t', 1, 60);
    const t60 = [await fieldsNow(), await noteNow()];
    const wantT = EN['curve.pushed_many'].replace('{i}', '2').replace('{list}', '3, 4');
    check('curve note: 60 °C typed into point 2 (points 3 and 4 at 52 and 55 °C) — both pushed along, a degree apart, and said',
      t60[0][4] === t60[0][2] + 1 && t60[0][6] === t60[0][2] + 2 && t60[1] === wantT, JSON.stringify([t60, wantT]));
    await typeIn('t', 0, 500);
    const edge = [await fieldsNow(), await noteNow()];
    const wantE = EN['curve.clamp_max_t'].replace('{i}', '1').replace('{limit}', EN.temp.replace('{c}', String(edge[0][0])));
    check('curve note: 500 °C typed into point 1 — held where the chart\'s edge leaves room for the three after it (a degree each), said',
      edge[0][0] === edge[0][6] - 3 && edge[0][2] === edge[0][6] - 2 && edge[1] === wantE, JSON.stringify([edge, wantE]));
    // back to the curve as it was, by typing (each change pushes only what it must)
    await typeIn('t', 0, 45);
    await typeIn('t', 3, 55);
    await typeIn('t', 1, 48);
    await typeIn('t', 2, 52);
    await typeIn('v', 0, 0);
    await typeIn('v', 1, 30);
    const back = [await fieldsNow(), await noteNow()];
    // (point 1 may stop at the chart's lower edge: the scale followed the points up to the edge and back — the next step sets 47 anyway)
    check('curve note: … typed back — the curve as before, no line', [45, 46, 47].includes(back[0][0]) && JSON.stringify(back[0].slice(1)) === JSON.stringify([0, 48, 30, 52, 70, 55, 100]) && back[1] === '', JSON.stringify(back));
    const first = `${part} .fan-curve-field input[data-axis="t"] >> nth=0`;
    await page.fill(first, '47');
    await page.press(first, 'Tab');
    await page.waitForTimeout(400);
    await goal('cool');
    k = await card();
    check('curve card: Kühl — 35 °C 0 %, 45 °C 100 %, only shown; the button «Back to your own curve», the line says his last one is kept',
      JSON.stringify(k.pts) === '[35,0,45,100]' && !k.fields && !k.handles && k.mine === EN['curve.customise_kept'] && k.hint === EN['curve.locked_kept'], JSON.stringify(k));
    await goal('own');
    k = await card();
    check('curve card: «Own curve» again — exactly his last own curve (47 °C)', JSON.stringify(k.pts) === '[47,0,48,30,52,70,55,100]', JSON.stringify(k));
    check('curve card: … at 100 % where «Quiet» is (55 °C) — no hint', !k.under, k.under);
    // 2026-11-20 (the owner): his own curve under 100 % where «Quiet» reaches it — one calm line with the numbers, gone again
    const second = `${part} .fan-curve-field input[data-axis="t"] >> nth=3`;
    await page.fill(second, '60');
    await page.press(second, 'Tab');
    await page.waitForTimeout(400);
    k = await card();
    const want = EN['curve.under_quiet'].replace('{c}', '55').replace('{pct}', '81');
    check('curve card: … the last point at 60 °C — at 55 °C only 81 %: «Quiet would be at 100 % there», a calm line (no callout)', k.under === want
      && !(await page.$(`${part} .fb-curve-under.callout`)), JSON.stringify([k.under, want]));
    await page.fill(second, '55');
    await page.press(second, 'Tab');
    await page.waitForTimeout(400);
    k = await card();
    check('curve card: … back at 55 °C — the hint gone', !k.under && JSON.stringify(k.pts) === '[47,0,48,30,52,70,55,100]', JSON.stringify(k));
    await goal('normal');
    // (the demo's «Zone 3» has nothing yet and would hold «Save» — removed first, as he would)
    await page.click('#sso .fb-zone-side .fb-item[data-row="zone3"]');
    await page.waitForTimeout(300);
    await page.click(`#sso .fb-zone-head .btn.plain:has-text("${EN['zones.remove']}")`);
    await page.waitForTimeout(400);
    await page.click(`#sso .fb-next .btn:not(.plain):has-text("${EN['zones.save']}")`);
    await page.waitForTimeout(800);
    const sent = h.posts.filter((x) => x.action === 'fanboy.zones_save').pop();
    const disk = sent && sent.data.zones.find((z) => z.id === 'disks');
    check('curve card: «Save» — the disk\'s goal Normal with his own curve kept beside it; no «Temperaturen», no source values',
      !!disk && JSON.stringify(disk.curves.disk) === JSON.stringify({ preset: 'normal', own: [[47, 0], [48, 30], [52, 70], [55, 100]] }) && !disk.kinds && disk.sources.every((x) => Object.keys(x).join() === 'id'), JSON.stringify(disk));
    check('curve card: no «Temperaturen» fold, no error', !(await page.$('#sso .fb-temps')) && !errors.length, errors.join(' | '));
    // a kept own curve of three points (the case's RAM, an earlier evening's) opens as it was — 2 to 6 points since curve-push
    await page.click('#sso .fb-zone-side .fb-item[data-row="case"]');
    await page.waitForTimeout(300);
    const casePart = '#sso .fb-curve-part[data-zone="case"]';
    const ramPick = await page.$(`${casePart} .fb-kindpick[data-kind="ram"]`);
    if (ramPick) { await ramPick.click(); await page.waitForTimeout(300); }
    const ram = await page.evaluate((sel) => [...document.querySelectorAll(sel + ' .fan-curve-field input')].map((i) => Number(i.value)), casePart);
    check('curve card: a kept own curve of three points (RAM 40/55/65 °C) opens as it was — three points, nothing added',
      JSON.stringify(ram) === '[40,25,55,60,65,100]', JSON.stringify(ram));
    await ctx.close();
    if (h.close) await h.close();
  }
  // ------------------------------------------- the desk's other pictures: a click never frames them (2026-11-20)
  {
    const h = await startHarness({ demo: true, names: DEMO_NAMES_EN });
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, colorScheme: 'dark' });
    await ctx.addInitScript(() => { try { localStorage.setItem('office.lang', 'en'); } catch (e) { /* none */ } });
    const page = await ctx.newPage();
    for (const [route, sel] of [['#/fanboy', '#sso .fan-server'], ['#/fanboy/history', '#sso .fb-hist-chart']]) {
      await page.goto(`${h.url}?theme=black${route}`, { waitUntil: 'load' });
      await page.waitForSelector(sel, { timeout: 15000 });
      const b = await (await page.$(sel)).boundingBox();
      await page.mouse.click(b.x + b.width / 2, b.y + b.height / 2);
      await page.waitForTimeout(200);
      const f = await page.evaluate(() => { const a = document.activeElement; return [a.tagName, getComputedStyle(a).outlineStyle]; });
      check(`pictures: a click on ${sel.replace('#sso ', '')} — no frame (the history chart keeps its keys: focused, but only the keyboard shows the ring)`, f[1] === 'none', JSON.stringify(f));
    }
    await ctx.close();
    if (h.close) await h.close();
  }
} catch (e) {
  failed.push(String(e && e.stack || e));
} finally {
  await browser.close();
}
console.log(`fanboy zones: ${failed.length ? `${failed.length} failed:\n  ${failed.join('\n  ')}` : 'all checks passed'}${opt.shots ? ` · pictures in ${opt.out}` : ''}`);
process.exit(failed.length ? 1 : 0);
