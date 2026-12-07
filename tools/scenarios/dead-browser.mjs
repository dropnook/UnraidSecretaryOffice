#!/usr/bin/env node
// The browser of the person in the held room (README.md, «A room for a person»): one headless Chrome stays open on the Mac,
// each call does one thing in it and shows what is on the page then - the text, the buttons and fields, a picture.
//
//   dead-browser.mjs --port <n> --pictures <folder> start <url>          the Chrome (a throw-away profile); prints its pid
//   dead-browser.mjs --port <n> --pictures <folder> see
//   dead-browser.mjs … open <url>                                        a page opened anew
//   dead-browser.mjs … click <text> [near <text>]                        what carries that text (several: the one nearest to the other text)
//   dead-browser.mjs … type <field> <value>                              into the field with that name
//   dead-browser.mjs … choose <field> <entry>                            in a list
// Exit: 0 done, 1 not found or not clear which, 2 wrong call or no browser.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { spawn } from 'node:child_process';
const require = createRequire(import.meta.url);
const args = process.argv.slice(2);
const opt = {};
while (/^--/.test(args[0] || '')) { opt[args.shift().slice(2)] = args.shift(); }
const [cmd, ...a] = args;
const die = (code, text) => { console.error(text); process.exit(code); };
if (!opt.port || !opt.pictures || !cmd) die(2, 'usage: see the head of this file');

// playwright-core and Chrome, found as page.mjs finds them
function playwright() {
  const tries = [process.env.USO_PLAYWRIGHT, 'playwright-core'];
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try { for (const d of fs.readdirSync(npx)) tries.push(path.join(npx, d, 'node_modules', 'playwright-core')); } catch (e) { /* none */ }
  for (const t of tries.filter(Boolean)) { try { return require(t); } catch (e) { /* the next */ } }
  return null;
}
const pw = playwright();
const chrome = [process.env.USO_CHROME, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/usr/bin/google-chrome', '/usr/bin/chromium'].find((p) => p && fs.existsSync(p));
if (!pw || !chrome) die(2, 'no playwright-core or no Chrome here');
const connect = () => pw.chromium.connectOverCDP(`http://127.0.0.1:${opt.port}`, { timeout: 10000 });

if (cmd === 'start') {
  const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'uso-dead-chrome-'));
  const p = spawn(chrome, ['--headless=new', `--remote-debugging-port=${opt.port}`, `--user-data-dir=${profile}`, '--window-size=1440,1000', '--lang=en-US', '--accept-lang=en-US,en',
    '--no-first-run', '--no-default-browser-check', '--disable-background-networking', a[0] || 'about:blank'], { detached: true, stdio: 'ignore' });
  p.unref();
  for (let i = 0; ; i++) { try { await (await connect()).close(); break; } catch (e) { if (i > 40) die(2, 'the browser does not start'); await new Promise((ok) => { setTimeout(ok, 250); }); } }
  console.log(`${p.pid} ${profile}`);
  process.exit(0);
}

const browser = await connect().catch(() => die(2, 'the browser is not open any more'));
const page = browser.contexts()[0].pages()[0];
const norm = (s) => String(s || '').replace(/\s+/g, ' ').trim();
// what a person can use on the page, each with its words; an open dialog or menu is what they see first
const things = () => page.evaluate(() => {
  const n = (s) => String(s || '').replace(/\s+/g, ' ').trim();
  const root = document.getElementById('sso') || document.body;
  const seen = (e) => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden'; };
  const dialog = document.getElementById('sso-dialog-backdrop');
  const top = dialog && !dialog.hidden ? dialog : root;
  document.querySelectorAll('[data-owner]').forEach((e) => e.removeAttribute('data-owner'));
  const out = [];
  const plain = 'button, a[href], [role=button], summary, label, input, select, textarea';
  // and whatever shows the hand under the mouse: a card, a row that unfolds
  const hand = (e) => getComputedStyle(e).cursor === 'pointer' && !e.closest(plain) && !(e.parentElement && getComputedStyle(e.parentElement).cursor === 'pointer');
  for (const e of top.querySelectorAll('*')) {
    if (!(e.matches(plain) || hand(e)) || !seen(e)) continue;
    const field = /^(INPUT|SELECT|TEXTAREA)$/.test(e.tagName);
    const lab = field ? (e.labels && e.labels[0] ? e.labels[0].innerText : '') || e.getAttribute('aria-label') || e.placeholder || e.name || e.id : '';
    const words = n(field ? lab : (e.innerText || e.getAttribute('aria-label') || e.title));
    if (!words || (e.tagName === 'LABEL' && e.control && !/^(checkbox|radio)$/.test(e.control.type))) continue;
    const i = out.length; e.setAttribute('data-owner', i);
    out.push({ i, kind: field && !/^(checkbox|radio|button|submit)$/.test(e.type) ? 'field' : 'click', tag: e.tagName.toLowerCase(), words: words.slice(0, 200), off: !!(e.disabled || e.getAttribute('aria-disabled') === 'true'),
      value: e.tagName === 'SELECT' ? [...e.options].map((o) => (o.selected ? `[${n(o.text)}]` : n(o.text))).join(' | ') : (/^(checkbox|radio)$/.test(e.type) ? (e.checked ? 'on' : 'off') : (e.type === 'password' ? '' : e.value || '')) });
  }
  return out;
});
async function calm(most = 12000) {
  let last = null, same = 0;
  for (const end = Date.now() + most; same < 4 && Date.now() < end;) {
    await page.waitForTimeout(250);
    const now = await page.evaluate(() => (document.getElementById('sso') || document.body).innerText).catch(() => null);
    same = now === last ? same + 1 : 0; last = now;
  }
}
async function show() {
  await calm();
  const t = await things();
  const text = await page.evaluate(() => {
    const d = document.getElementById('sso-dialog-backdrop');
    return { dialog: d && !d.hidden ? d.innerText : '', page: (document.getElementById('sso') || document.body).innerText };
  });
  fs.mkdirSync(opt.pictures, { recursive: true });
  const n = String(fs.readdirSync(opt.pictures).filter((f) => /^\d+\.png$/.test(f)).length + 1).padStart(3, '0');
  const f = path.join(opt.pictures, `${n}.png`);
  await page.screenshot({ path: f, fullPage: !text.dialog }).catch(() => {});
  fs.writeFileSync(path.join(opt.pictures, `${n}.txt`), `${text.page}\n`);
  if (text.dialog) console.log(`A WINDOW IS OPEN OVER THE PAGE:\n${text.dialog}`); else console.log(text.page);
  const b = [...new Set(t.filter((x) => x.kind === 'click' && x.tag !== 'label').map((x) => `[${x.words.slice(0, 70)}]${/^(on|off)$/.test(x.value) && x.tag === 'input' ? (x.value === 'on' ? ' (ticked)' : ' (not ticked)') : ''}${x.off ? ' (grey)' : ''}`))];
  console.log(`\n--- to click: ${b.join(' ')}`);
  for (const x of t.filter((y) => y.kind === 'field')) console.log(`--- field «${x.words}»: ${x.value}`);
  console.log(`--- picture: ${f}`);
}
async function find(kind, want, near) {
  const all = (await things()).filter((x) => x.kind === kind);
  const w = norm(want).toLowerCase();
  let hit = all.filter((x) => x.words.toLowerCase() === w);
  if (!hit.length) hit = all.filter((x) => x.words.toLowerCase().includes(w));
  // a label and its box are one thing
  if (hit.length > 1 && hit.some((x) => x.tag === 'label')) hit = hit.filter((x) => x.tag === 'label');
  if (hit.length > 1 && near) {
    const far = await page.evaluate(([ids, text]) => ids.map((i) => {
      let e = document.querySelector(`[data-owner="${i}"]`), n = 0;
      while (e && !e.innerText.replace(/\s+/g, ' ').toLowerCase().includes(text)) { e = e.parentElement; n++; }
      return e ? e.innerText.length * 100 + n : Infinity;
    }), [hit.map((x) => x.i), norm(near).toLowerCase()]);
    const min = Math.min(...far);
    hit = min === Infinity ? [] : hit.filter((x, k) => far[k] === min);
  }
  if (!hit.length) die(1, `nothing on the page is called «${want}»${near ? ` near «${near}»` : ''}`);
  if (hit.length > 1) die(1, `${hit.length} things are called «${want}»: say which with  near "<words beside it>"`);
  if (hit[0].off) die(1, `«${want}» is grey: it can't be used now`);
  return page.locator(`[data-owner="${hit[0].i}"]`);
}
if (cmd === 'open') { await page.goto('about:blank'); await page.goto(a[0], { waitUntil: 'load', timeout: 30000 }).catch((e) => die(1, `the page does not open: ${e.message.split('\n')[0]}`)); }
else if (cmd === 'click') { if (!a[0]) die(2, 'click what?'); await (await find('click', a[0], a[1] === 'near' ? a[2] : null)).click({ timeout: 8000 }).catch((e) => die(1, `it can't be clicked: ${e.message.split('\n')[0]}`)); }
else if (cmd === 'type') { await (await find('field', a[0] || '', null)).fill(a[1] || '', { timeout: 8000 }); }
else if (cmd === 'choose') { await (await find('field', a[0] || '', null)).selectOption({ label: a[1] || '' }, { timeout: 8000 }).catch(() => die(1, `the list has no «${a[1]}»`)); }
else if (cmd !== 'see') die(2, `unknown: ${cmd}`);
await show();
process.exit(0);
