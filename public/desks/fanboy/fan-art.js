/* Fanboy's pictures (public/desks/fanboy/fan-art.js): the fan wheel, the server picture, the curve editor and the
   catalogue picker — drawn by code, no fixed text: every word comes from the caller (the desk's lang files), the
   components bring only numbers and shapes. Plain DOM, no Office.* needed; styles in fan-art.css beside this file
   (loaded once by FanArt.styles(), nested in #sso like every desk's). Everything shows inside #sso.

   window.FanArt = {
     wheel(fan)                → { el, update(fan), destroy() }        one fan, turning as fast as it really turns
     server(picture, opts)     → { el, update(picture), destroy() }    the zones with their fans and heat sources
     curve(opts)               → { el, set(points), destroy() }        temperature → percent (or rpm), points to drag
     picker(opts)              → { el, set(value), destroy() }        a fan from the catalogue, or «other fan» by hand
     catalog(url?)             → Promise<{ v, fans: [...] }>           fans-catalog.json beside this file
     turns(rpm, min, max)      → turns per second the picture shows (0, or 0.12 … 1.1, eased)
     masonry(heights, n, gap)  → each card's column: into the shortest so far, ties the leftmost (server()'s opts.stacks)
     gap() / setGap(v)         → 'light' | 'dark': the air between the blades, one choice for every fan in this browser
     openOf(mm), tipOf(mm)     → the frame's opening (frame units 0 … 100) and the blades' tips (the rotor's -50 … 50)
     COLOURS, STATES, PLACES, KINDS, FLOWS, SIDES,                     the keys the caller may pass
     LOOK_COLOURS, STYLES, SHAPES                                      … and a model's look may use
   }

   A fan (wheel(), and every entry of a zone's fans):
     { id, label, sub, title, badge,             words: name under the wheel, a line under it (rpm, percent …),
                                                 the tooltip, a small mark on the wheel («BIOS») — all optional
       mm: 40…200 (120), blades: 5…11 (7, or       how the real one looks
                                                 the look's style's own: STYLE_BLADES)
       rpm: number | null,                       measured speed; null = no feedback
       min, max: rpm range (catalogue or measured; unknown → 20 % … 100 % of 2000)
       state: 'run' | 'stopped' | 'unknown' | 'bios' | 'empty'
              run      turns as measured
              stopped  stands still although it should run: red frame
              unknown  no feedback (rpm null): stands, dashed frame
              bios     the BIOS controls it: turns as measured (when it reports), dotted frame, badge
              empty    nothing attached: the dotted frame alone — no fan, no turning, no air
       colour: 'auto' | 'black' | 'graphite' | 'grey' | 'white' | 'slate' | 'accent'   the wheel's colour (blades and hub):
                                                 'auto' = the model's (look) or the neutral one; any other wins over the look —
                                                 and paints a model's frame too («my copy is black»); 'accent' the wheel alone
       look: { frame, blades, hub, pads,         the model's own look (fans-catalog.json): colours from LOOK_COLOURS
               style, shape, vanes, rim,         (pads null = none), style from STYLES (the blades' character),
               sticker, sticker_colour,          shape from SHAPES (square with screw holes, round ring, L-shaped pads
               hub_size, struts, reverse }       in the corners, triangular corner pieces), hub_size: the hub's share of
                                                 the blades' radius (null: from the size), struts: the motor's struts seen
                                                 behind the blades (0 none), reverse: a reverse-blade fan — its blades
                                                 mirrored, turning as usual (see «reverse» below),
                                                 vanes: fixed guide vanes in front (0 = none), rim: true = a closed wheel
                                                 (a ring round the blade tips), sticker: the model's name as
                                                 plain text on the hub (lines split by «\n», on a sticker of
                                                 sticker_colour; only where the wheel is drawn ≥ 72 px) — optional,
                                                 none = the neutral wheel («other fan»)
       reverse: true | false                     a reverse-blade fan (wins over look.reverse; 2026-11-20, the owner): its
                                                 blades drawn mirrored, the wheel turning the same way. Seen from the open
                                                 side a usual fan's blade tips lean counter-clockwise and it turns that
                                                 way (the makers' photos, Noctua's arrow); a reverse one «spins normally,
                                                 but the blades are inverted» (Corsair). Its air keeps the flow it is
                                                 given: in or out of the case is how it is mounted
       place: 'front' | 'rear' | 'top' | 'bottom' | 'side' | 'cpu' | 'inside'   (server picture only: the wall of its zone
                                                 it sits in — cpu and inside: on no wall, among the heat sources)
       flow: 'in' | 'out'                        the air: streaks coming to the wheel or leaving it, more and quicker the
                                                 faster it turns, none while it stands, calmer for a BIOS fan. Without a
                                                 flow they just leave it; in the server picture front and bottom fans take
                                                 air in, rear and top ones let it out
       side: 'right' | 'left' | 'top' | 'bottom' where the streaks are (wheel alone: right, left for flow in; the server
                                                 picture sets it from place) · air: false — no streaks at all
       caption: 'below' | 'right' | 'left'      where the words stand (default below; the server picture sets it)
       px: size in pixels (default from mm; in the server picture opts.px, 46) }

   The server picture (server()):
     { zones: [{
         id, name,                               the zone's key and its name
         note,                                   one line under the name (the curve, the percent it asks for) — optional
         fans: [fan, …],                         as above: `place` puts it in that wall, `flow` says which way the air
                                                 goes; the zone's own air drifts from its intake to its exhaust, as fast
                                                 as its fans turn on average
         sources: [{ id, label, kind, temp, asleep, limit, title, sub }],
                                                 kind: 'disk' | 'nvme' | 'cpu' | 'ram' | 'board' | 'gpu' | 'other';
                                                 temp °C or null; asleep: true for a sleeping disk (no temp read);
                                                 limit °C: from limit-5 the chip turns orange, from limit red
         warmest: source id                      optional; else the warmest temp of the zone (asleep and null left out)
       }, …] }
     opts.texts: { temp(t) → '41 °C', asleep → 'asleep', warmest → 'warmest', none → 'no heat source' }; opts.px: the wheels' size (46);
                 opts.sized: true — each wheel by its fan's size around px (a 120 mm one px, an 80 mm one smaller, a 140 mm
                 one bigger: sizedPx()); off by default — the overview's picture has it on (2026-11-20, the owner)
                 opts.air: false — no air at all (the zones' and the fans')
                 opts.stacks: () → n — the zones in n columns side by side (masonry, 2026-11-22, the owner: no empty space
                 under a short zone beside a tall one): each zone into the column that is shortest so far (ties: the
                 leftmost — the first ones left to right). Placed when drawn first, when the zones (their ids) or n change
                 and when the picture's width changes — never on a refresh of the values (nothing jumps); opts.aside(zone)
                 → true: that zone stays out of the columns, after them (the caller's CSS places it). Without stacks the
                 zones are the root's children, as before.

   The curve editor (curve()):
     opts = { points: [{ t: °C, v: percent or rpm }, …] (≥ 2), unit: 'percent' | 'rpm',
              tMin 20, tMax 80, vMin 0, vMax 100 (rpm: the fan's max), floor (lowest stable value, a dashed line;
              floorFrom: the degrees it starts at — a fan that may stand stands left of it),
              now (the zone's temperature now, a mark), fan: a wheel's fan (mm, blades, min, max, colour, look),
              rpmAt(percent) → rpm (the fan's measured table; else percent of max, never under min),
              apply(v) → the value as the control applies it (the fan's floor, its standstill): drawn bold and filled,
              the points' own line thin where he drags (none: the points are the truth),
              texts: { axisT, axisV, tickT(t), tickV(v), point(i, n) → aria label, value(t, v) → aria value text,
                       readout(t, v, rpm) → the line beside the wheel, floor, now },
              onInput(points) while dragging, onChange(points) when a change is done,
              wheel: false — no wheel beside the chart: the readout is a line of text under it (2026-11-20, the owner),
              locked: true — a fixed curve, only shown (2026-11-29, a forum user tried to drag a preset's points and type
                into its locked fields): the line with small plain dots and its labels — no handles, no grab cursor, no
                fields, no «+»; nothing is dragged, added or taken away (the page offers its own way to make it his),
              minPoints 2, maxPoints 6 — how few and how many points he may have }
     A point is dragged, or typed in the fields under the chart (the keyboard's way): it goes where it is put, and the
     points it would pass are pushed along (2026-11-21, the owner: «wenn ich einen Punkt ziehe, dann will ich das auch!»)
     — the ones after it at least 1 °C further right and never lower, the ones before it at least 1 °C further left and
     never higher; only the chart's edge stops them (and so the point). A pushed point stays where it was pushed.
     Double click (a double tap) on the curve adds a point there, on a point removes it — between minPoints and
     maxPoints; the fields have «+» and «×» for the same without a pointer. texts: added, removed, full(max), few(min),
     pushed(i, list), howto, add, remove(i).

   The picker (picker()):
     opts = { catalog: { fans: [...] }, value: { id } | { mm, blades } (other fan), colour (the user's, 'auto'),
              preview: false — no wheel and no blades' number of the picker's own (the caller draws the fan and has that control),
              texts: { brand, model, other, choose, size, blades, mm(n) → '120 mm', option(fan) → model's line,
                       facts(fan) → a line about the chosen fan }, onChange(fan) }
     onChange gets { id, brand, model, mm, blades, generic, look } (other fan: id null, brand null,
     look null). The picker's wheel shows the chosen model's look in the user's colour; picker.colour(c) changes it. */
(function () {
  'use strict';
  if (window.FanArt) return;

  const SVG = 'http://www.w3.org/2000/svg';
  const COLOURS = ['auto', 'black', 'graphite', 'grey', 'white', 'slate', 'accent'];
  const STATES = ['run', 'stopped', 'unknown', 'bios', 'empty'];
  const PLACES = ['front', 'rear', 'top', 'bottom', 'side', 'cpu', 'inside'];
  const INSIDE = ['cpu', 'inside'];          // on no wall: drawn among the zone's heat sources, the air passing front to rear
  const KINDS = ['disk', 'nvme', 'cpu', 'ram', 'board', 'gpu', 'other'];
  // a model's look: its colours by name (fan-art.css turns each into the office's palette), its blades' character, its frame
  // 2026-11-20 (the owner: «mehr Farben auch rot grün blau»): red … purple, made from Unraid's palette like the others
  const LOOK_COLOURS = ['black', 'charcoal', 'graphite', 'grey', 'silver', 'white', 'beige', 'brown', 'frost', 'red', 'orange', 'yellow', 'green', 'blue', 'purple'];
  const DARK = ['black', 'charcoal', 'graphite', 'grey', 'brown', 'red', 'green', 'blue', 'purple'];   // a sticker of these carries light letters
  const STYLES = ['swept-narrow', 'swept-wide', 'broad', 'short-broad', 'straight', 'sickle', 'sickle-wide'];
  const SHAPES = ['square', 'ring', 'pads', 'corner', 'block'];
  // what covers the hub (2026-11-20, a maker's signature, drawn at every size): a flat badge (sticker), a badge with a light
  // ring round it (ring), a metal medallion (metal), a lit, frosted centre (glow), a square plate (plate), a plain cap with
  // a small light centre (dot), a cap with four lobes at its edge (lobed); look.accent: the ring's or the centre's colour
  const HUB_KINDS = ['sticker', 'ring', 'metal', 'glow', 'plate', 'dot', 'lobed'];
  let uid = 0;                     // each picture's own gradients: ids unique on the page (their colours are its own)
  const STICKER_PX = 72;           // the model's name on the hub only where the wheel is at least this big
  const GLIDE_MS = 900;            // a new speed glides in over this long, never a jump
  const ME = document.currentScript && document.currentScript.src;

  const num = (v, d) => (typeof v === 'number' && isFinite(v) ? v : d);
  const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));
  const pick = (v, list, d) => (list.includes(v) ? v : d);
  const text = (v) => (v == null ? '' : String(v));
  function el(tag, cls, content) {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (content != null) n.textContent = content;
    return n;
  }
  function svg(tag, attrs) {
    const n = document.createElementNS(SVG, tag);
    for (const k in attrs || {}) n.setAttribute(k, attrs[k]);
    return n;
  }

  /**
   * The air between the blades (2026-11-21, the owner: «Hell soll dann default sein immer und wer will kann den Schalter für
   * alle auf dunkle-luft stellen»): the frame's opening is filled from behind (frameSvg's .fan-gap) — light in every theme, or
   * dark for every fan when chosen. Only the air: frame, blades and hub keep their colours. The choice is one per browser,
   * kept under the office's own key (core.js Office.store: 'office.' + key) and read here, so Unraid's Dashboard tile, which
   * loads this file without core.js, draws the same; shown as <html data-fan-gap="dark"> (fan-art.css), at once, and in
   * another tab through the storage event.
   */
  const GAP_KEY = 'office.fanboy.gap';
  const paged = () => !!(document.documentElement && document.documentElement.dataset);     // a real page (not the suite's node run)
  function gap() {
    let v = null;
    if (paged()) try { v = window.localStorage.getItem(GAP_KEY); } catch (e) { /* blocked: the default */ }
    return v === 'dark' ? 'dark' : 'light';
  }
  function gapShow(v) {
    if (!paged()) return;
    const r = document.documentElement;
    if (v === 'dark') r.dataset.fanGap = 'dark';
    else delete r.dataset.fanGap;
    if (typeof document.dispatchEvent === 'function') document.dispatchEvent(new CustomEvent('fanart-gap', { detail: v }));     // the switch shows it
  }
  function setGap(v) {
    const want = v === 'dark' ? 'dark' : 'light';
    if (paged()) try {
      if (want === 'dark') window.localStorage.setItem(GAP_KEY, want);
      else window.localStorage.removeItem(GAP_KEY);    // light is the default: nothing kept
    } catch (e) { /* not kept: this page shows it anyway */ }
    gapShow(want);
    return want;
  }
  gapShow(gap());
  if (typeof window.addEventListener === 'function') window.addEventListener('storage', (e) => { if (e.key === GAP_KEY || e.key === null) gapShow(gap()); });

  /** fan-art.css beside this file, once (the desk loads only its desk.css by itself; src/page.php) */
  function styles() {
    if (!ME || document.getElementById('fan-art-css')) return;
    const l = document.createElement('link');
    l.id = 'fan-art-css';
    l.rel = 'stylesheet';
    l.href = ME.replace(/fan-art\.js(\?.*)?$/, (m, q) => `fan-art.css${q || ''}`);
    document.head.appendChild(l);
  }

  /**
   * The picture's speed: it hints at the real one, never 1:1. 0 rpm stands; up to 70 % of the fan's min … max range it
   * turns 0.12 … about 0.91 times a second, eased (the share to the power 0.6), so slow looks pleasantly slow; from there
   * to max it runs away to 2.2 turns (2026-11-21, the owner: «ab 70 % bis 100 % noch schneller, man darf sehen, dass die
   * Dinger rennen»). 11 blades at 2.2 turns: 13.2° a frame at 60 Hz, under half their spacing (16.4°) — no strobing
   * backwards. Below min down to 0 in proportion, above max stays at the top. Unknown range: 20 % … 100 % of 2000 rpm.
   */
  const SLOW = 0.12, FAST = 1.1, EASE = 0.6, RUN_FROM = 0.7, TOP = 2.2;
  // above this many turns a second the struts behind fade out (and back below FAST_OFF): a third of the way up
  const FAST_ON = 0.42, FAST_OFF = 0.32;
  function turns(rpm, min, max) {
    if (!(typeof rpm === 'number' && rpm > 0)) return 0;
    const hi = num(max, 0) > 0 ? max : 2000;
    const lo = num(min, 0) > 0 && min < hi ? min : hi * 0.2;
    if (rpm <= lo) return SLOW * rpm / lo;
    const share = Math.min(1, (rpm - lo) / (hi - lo));
    const eased = (x) => SLOW + (FAST - SLOW) * Math.pow(x, EASE);
    if (share <= RUN_FROM) return eased(share);
    return eased(RUN_FROM) + (TOP - eased(RUN_FROM)) * (share - RUN_FROM) / (1 - RUN_FROM);
  }

  // ------------------------------------------------------------------------------------------------ the wheel
  /** Pixels for a fan of this size: a 200 mm fan bigger than an 80 mm one, but not 2.5 times */
  const pxOf = (mm) => Math.round(28 + 0.3 * mm);
  /** … and around a given size (the server picture's opts.sized): 120 mm = px, 80 mm 0.8 px, 140 mm 1.1 px, 200 mm 1.4 px */
  const sizedPx = (px, mm) => Math.round(px * pxOf(clamp(num(mm, 120), 40, 200)) / pxOf(120));

  /**
   * The blades' character (a model's look.style), each blade from the hub to the rim: w its width at the hub and wt at the
   * tip (shares of the step between two blades), s how far its tip leans ahead (share of the step + s0 degrees), p how
   * late the leading edge bends (1 evenly, 2 mostly at the tip: a sickle), q the same for the trailing edge (above p: the
   * blade widens toward its tip). Seen from the open side, as the makers' photos show them: the tips lean
   * counter-clockwise, the way the wheel turns. No style = the neutral wheel.
   */
  const BLADE = {
    '': { w: 0.55, wt: 0.8, s: 0.42, s0: 8, p: 1.3, q: 1.3 },
    'swept-narrow': { w: 0.42, wt: 0.62, s: 0.62, s0: 10, p: 1.5, q: 1.4 },     // many slim blades swept far (Noctua NF-A12x25)
    'swept-wide': { w: 0.5, wt: 0.76, s: 0.5, s0: 9, p: 1.3, q: 1.2 },         // few wide blades, their tips nearly touching (pressure)
    broad: { w: 0.7, wt: 0.84, s: 0.24, s0: 5, p: 1.1, q: 1.0 },                // broad paddles, little sweep
    'short-broad': { w: 0.58, wt: 0.9, s: 0.4, s0: 6, p: 1.7, q: 1.1 },        // short and broad on a big hub, the tip wider (NF-A8)
    straight: { w: 0.48, wt: 0.56, s: 0.1, s0: 2, p: 1.0, q: 1.0 },             // plain, nearly straight blades
    sickle: { w: 0.3, wt: 0.42, s: 0.95, s0: 16, p: 1.9, q: 1.9 },              // long slim sickles
    'sickle-wide': { w: 0.34, wt: 0.74, s: 0.62, s0: 12, p: 1.7, q: 1.35 },     // long sickles widening to a broad tip (NF-A14)
  };
  /** a style's blades where the maker doesn't say how many (the catalogue's blades null) */
  const STYLE_BLADES = { 'swept-narrow': 9, 'swept-wide': 5, broad: 7, 'short-broad': 7, straight: 7, sickle: 7, 'sickle-wide': 9 };
  const pt = (r, deg) => {
    const q = (deg - 90) * Math.PI / 180;
    return [r * Math.cos(q), r * Math.sin(q)];
  };
  const xy = ([x, y]) => `${x.toFixed(2)} ${y.toFixed(2)}`;
  /** a smooth line through the points (Catmull-Rom as cubic curves): «C…» from the first, which the caller has reached */
  function through(ps) {
    let d = '';
    for (let i = 0; i < ps.length - 1; i++) {
      const a = ps[Math.max(0, i - 1)], b = ps[i], c = ps[i + 1], e = ps[Math.min(ps.length - 1, i + 2)];
      d += ` C${xy([b[0] + (c[0] - a[0]) / 6, b[1] + (c[1] - a[1]) / 6])} ${xy([c[0] - (e[0] - b[0]) / 6, c[1] - (e[1] - b[1]) / 6])} ${xy(c)}`;
    }
    return d;
  }
  const SAMPLES = [0, 0.3, 0.6, 0.82, 1];
  /** One blade from the hub (rh) to the tip (rt) at angle a (degrees, 0 = up, clockwise), its tip leaning counter-clockwise */
  function bladePath(a, n, rh, rt, style) {
    const step = 360 / n;
    const k = BLADE[style] || BLADE[''];
    const s = k.s * step + k.s0;
    const r = (u) => rh + (rt - rh) * u;
    const lead = SAMPLES.map((u) => pt(r(u), a - s * Math.pow(u, k.p)));
    const trail = SAMPLES.map((u) => pt(r(u), a - s * Math.pow(u, k.q) + step * (k.w + (k.wt - k.w) * u))).reverse();
    return `M${xy(lead[0])}${through(lead)} A${rt} ${rt} 0 0 1 ${xy(trail[0])}${through(trail)} A${rh} ${rh} 0 0 0 ${xy(lead[0])}Z`;
  }

  /** The hub's share of the blades' radius: the model's (hub_size), else a big fan's is smaller; with a sticker at least 0.38 */
  const hubShare = (mm, sticker, size) => (typeof size === 'number' && size > 0 ? clamp(size, 0.2, 0.6)
    : Math.max(clamp(0.42 - mm * 0.0009, 0.24, 0.4), sticker ? 0.38 : 0));
  /** The opening's radius (viewBox 0 … 100): a small fan's frame is broader round its opening than a big one's */
  const openOf = (mm) => 47.5 - clamp((120 - mm) * 0.06, 0, 3);
  /**
   * Where the blades' tips end (2026-11-21, the owner: «wenn die Blätter nicht ganz bis zum Lüfter andocken sondern zwischen
   * Lüfter und Aussengehäuse noch etwas Luft ist, erkennt man die Blätter extrem viel besser»): short of the frame, a ring of
   * air all round between the wheel and the frame's lip — a real fan's tip clearance, drawn larger than life. In the rotor's
   * units (viewBox -50 … 50, laid on 95 % of the box: fan-art.css .fan-rotor inset 2.5 %): the lip's inner edge (frameSvg:
   * r open - 1, stroke 2.2 in fan-art.css) less TIP_AIR of the opening's radius. The hub keeps its size (TIP_HUB: frontSvg's
   * sticker and the struts' mount sit on it).
   */
  const TIP_AIR = 0.06, ROTOR_SCALE = 0.95, LIP_IN = 2.1, TIP_HUB = 48.5;
  const tipOf = (mm) => (openOf(mm) - LIP_IN - openOf(mm) * TIP_AIR) / ROTOR_SCALE;
  /** a gradient of its own, its stops coloured by the stylesheet (class per stop: the wheel's own colour tokens) */
  function grad(kind, id, attrs, stops) {
    const g = svg(kind, Object.assign({ id }, attrs));
    for (const [offset, cls] of stops) g.appendChild(svg('stop', { offset, class: cls }));
    return g;
  }
  /**
   * The turning part: blades and hub, centred on 0 0 (viewBox -50 … 50, the opening's radius there 50). Depth by gradients
   * that turn with it (2026-11-20, the owner: «3D-Effekt»): each blade light at its leading tip, darker toward its root and
   * trailing edge (the same blade drawn once at 0° and turned: one gradient fits all); the hub domed — a centred gradient,
   * the same at every angle. The browser draws it once into the turning layer: no repaint while it turns.
   */
  function rotorSvg(mm, blades, style, sticker, rim, size, reverse) {
    const s = svg('svg', { viewBox: '-50 -50 100 100', 'aria-hidden': 'true', focusable: 'false' });
    const id = `fan-g${++uid}`;
    const defs = svg('defs');
    defs.append(grad('linearGradient', `${id}b`, { x1: 0, y1: 0, x2: 1, y2: 1 }, [[0, 'fan-gb-0'], [0.45, 'fan-gb-1'], [1, 'fan-gb-2']]),
      grad('radialGradient', `${id}h`, { r: 0.5 }, [[0, 'fan-gh-0'], [0.65, 'fan-gh-1'], [1, 'fan-gh-2']]));
    s.appendChild(defs);
    const rt = tipOf(mm), rh = TIP_HUB * hubShare(mm, sticker, size);       // the tips short of the frame (tipOf), the hub as before
    // reverse blades: mirrored, inside the turning part — it keeps its direction (Corsair: «they spin normally, but the
    // blades are inverted»)
    const g = svg('g', reverse ? { class: 'fan-blades', transform: 'scale(-1 1)' } : { class: 'fan-blades' });
    const d = bladePath(0, blades, rh - 1, rt, style);
    for (let i = 0; i < blades; i++) {
      const b = svg('path', { d, transform: `rotate(${(i * 360 / blades).toFixed(3)})` });
      b.style.fill = `url(#${id}b)`;
      g.appendChild(b);
    }
    s.appendChild(g);
    if (rim) s.appendChild(svg('circle', { class: 'fan-rim', r: rt - 1.4 }));       // a closed wheel: the blades held by a ring — it stands off the frame with them
    const hub = svg('circle', { class: 'fan-hub', r: (rh + 0.5).toFixed(2) });
    hub.style.fill = `url(#${id}h)`;
    s.appendChild(hub);
    return s;
  }

  /**
   * The housing: a rounded square with the round opening and the four screw holes (square), the same with an L-shaped pad
   * in each corner (pads) or a triangular piece over each corner (corner), or only a ring round the opening (ring). Between
   * the blades only air — light, or dark when chosen for all fans (.fan-gap, 2026-11-21; before: the page showed through) — but the
   * motor's thin struts and its mount under the hub. Depth: the frame bevelled (light from the upper left), the opening's
   * lip recessed, a soft shadow where the wheel sits in it. All of it stands still: drawn once.
   */
  const CORNERS = [[8.5, 8.5], [91.5, 8.5], [8.5, 91.5], [91.5, 91.5]];
  const circle = (r) => `M50 ${(50 - r).toFixed(2)}A${r} ${r} 0 1 0 50 ${(50 + r).toFixed(2)}A${r} ${r} 0 1 0 50 ${(50 - r).toFixed(2)}Z`;
  /** a round hole at x y (a subpath: with fill-rule evenodd the page shows through it) */
  const hole = (x, y, r) => ` M${(x - r).toFixed(2)} ${y}a${r} ${r} 0 1 0 ${2 * r} 0a${r} ${r} 0 1 0 ${-2 * r} 0Z`;
  const SCREW = 2.6;
  function frameSvg(shape, mm, struts, hub) {
    const s = svg('svg', { viewBox: '0 0 100 100', class: 'fan-frame', 'aria-hidden': 'true', focusable: 'false' });
    const id = `fan-g${++uid}`;
    const bevel = [[0, 'fan-gf-0'], [0.5, 'fan-gf-1'], [1, 'fan-gf-2']];
    const defs = svg('defs');
    defs.append(grad('linearGradient', `${id}f`, { x1: 0, y1: 0, x2: 1, y2: 1 }, bevel),
      grad('linearGradient', `${id}l`, { x1: 1, y1: 1, x2: 0, y2: 0 }, bevel),
      // the opening's shade only right at the lip: since the blades end short of the frame (tipOf) the air there shows, and
      // a shade from 0.84 on greyed that ring (2026-11-21, the owner: «zwischen dem Blattrand und dem Lüftergehäuse grau»)
      grad('radialGradient', `${id}s`, { r: 0.5 }, [[0, 'fan-gs-0'], [0.97, 'fan-gs-0'], [1, 'fan-gs-1']]));
    s.appendChild(defs);
    const ring = shape === 'ring';
    const open = openOf(mm);
    // the air between the blades: the opening filled from behind, under the struts and the shade (fan-art.css .fan-gap)
    s.appendChild(svg('circle', { class: 'fan-gap', cx: 50, cy: 50, r: open }));
    if (struts > 0) {
      // the struts: thin straight bars from the motor to the frame, a little off the radius (as most makers build them);
      // many of them make a grille
      const g = svg('g', { class: 'fan-struts' + (struts > 8 ? ' fan-grille' : '') });
      for (let i = 0; i < struts; i++) {
        const a = 20 + i * 360 / struts;
        const [x0, y0] = pt(open * hub * 0.95, a - 6), [x1, y1] = pt(open + 0.5, a + 8);
        g.appendChild(svg('line', { x1: (50 + x0).toFixed(2), y1: (50 + y0).toFixed(2), x2: (50 + x1).toFixed(2), y2: (50 + y1).toFixed(2) }));
      }
      s.appendChild(g);
      s.appendChild(svg('circle', { class: 'fan-mount', cx: 50, cy: 50, r: (open * hub * 1.02).toFixed(2) }));
    }
    s.appendChild(svg('circle', { class: 'fan-shade', cx: 50, cy: 50, r: open, fill: `url(#${id}s)` }));
    const housing = svg('path', { class: 'fan-housing', 'fill-rule': 'evenodd',
      d: (ring ? circle(49.5) + ' ' : 'M11 1H89A10 10 0 0 1 99 11V89A10 10 0 0 1 89 99H11A10 10 0 0 1 1 89V11A10 10 0 0 1 11 1Z ') + circle(open)
        + (ring ? '' : CORNERS.map(([x, y]) => hole(x, y, SCREW)).join('')) });
    housing.style.fill = `url(#${id}f)`;
    s.appendChild(housing);
    const lip = svg('circle', { class: 'fan-lip', cx: 50, cy: 50, r: (open - 1).toFixed(2) });
    lip.style.stroke = `url(#${id}l)`;
    s.appendChild(lip);
    if (ring) return s;
    for (const [x, y] of CORNERS) {
      if (shape === 'pads') s.appendChild(svg('path', { class: 'fan-pad', 'fill-rule': 'evenodd', d: padPath(x, y) + hole(x, y, SCREW) }));
      if (shape === 'corner' || shape === 'block') s.appendChild(svg('path', { class: 'fan-pad', 'fill-rule': 'evenodd', d: cornerPath(x, y, shape === 'block' ? 28 : 19) + hole(x, y, SCREW) }));
      s.appendChild(svg('circle', { class: 'fan-screw', cx: x, cy: y, r: SCREW }));
    }
    return s;
  }
  /** A corner pad: from the frame's corner to the opening's edge (an L of rubber, its inner side round) */
  function padPath(x, y) {
    const sx = x < 50 ? 1 : -1, sy = y < 50 ? 1 : -1;
    const cx = x < 50 ? 1.6 : 98.4, cy = y < 50 ? 1.6 : 98.4;               // the frame's outer corner
    const a = 17;                                                            // the pad's reach along each side
    const p = (dx, dy) => `${(cx + sx * dx).toFixed(2)} ${(cy + sy * dy).toFixed(2)}`;
    return `M${p(9, 0)}H${(cx + sx * a).toFixed(2)}Q${p(a - 1, 6)} ${p(10.5, 10.5)}Q${p(6, a - 1)} ${p(0, a)}V${(cy + sy * 9).toFixed(2)}A9 9 0 0 ${sx === sy ? 1 : 0} ${p(9, 0)}Z`;
  }
  /** A corner piece: a triangle over the frame's corner, its long side cut straight across toward the opening (NF-A14) */
  function cornerPath(x, y, a) {                                           // a: its reach along each side (block: a big solid one)
    const sx = x < 50 ? 1 : -1, sy = y < 50 ? 1 : -1;
    const cx = x < 50 ? 1 : 99, cy = y < 50 ? 1 : 99;
    const p = (dx, dy) => `${(cx + sx * dx).toFixed(2)} ${(cy + sy * dy).toFixed(2)}`;
    return `M${p(10, 0)}H${(cx + sx * a).toFixed(2)}L${p(0, a)}V${(cy + sy * 10).toFixed(2)}A10 10 0 0 ${sx === sy ? 1 : 0} ${p(10, 0)}Z`;
  }

  /** What stands still in front of the blades: a model's guide vanes and the sticker with its name (viewBox 0 … 100) */
  function frontSvg(look, mm, px) {
    const s = svg('svg', { viewBox: '0 0 100 100', class: 'fan-front', 'aria-hidden': 'true', focusable: 'false' });
    // the hub in these units: the rotor's hub (TIP_HUB 48.5 of its viewBox's 50 times the hub's share) — the blades' tips end short of it (tipOf)
    const rh = openOf(mm) * 0.97 * hubShare(mm, stickerShown(look, px), look && look.hub_size);
    if (look && look.vanes) {
      const g = svg('g', { class: 'fan-vanes' });
      for (let i = 0; i < look.vanes; i++) {
        const a = (i * 360 / look.vanes - 90) * Math.PI / 180, b = a - 0.32;
        const at = (r, q) => `${(50 + r * Math.cos(q)).toFixed(2)} ${(50 + r * Math.sin(q)).toFixed(2)}`;
        g.appendChild(svg('path', { d: `M${at(rh, a)}Q${at((rh + openOf(mm)) / 2, a - 0.1)} ${at(openOf(mm), b)}` }));
      }
      s.appendChild(g);
    }
    if (look) {
      // the hub's cover, the maker's signature (look.hub_kind), at every size; the model's name on it only from STICKER_PX
      const kind = look.hub_kind;
      const r = rh * (kind === 'metal' || kind === 'glow' ? 0.9 : 0.78);
      if (kind === 'plate') {
        const a = r * 1.5;
        s.appendChild(svg('rect', { class: 'fan-badge-disc', x: (50 - a / 2).toFixed(2), y: (50 - a / 2).toFixed(2), width: a.toFixed(2), height: a.toFixed(2), rx: (a * 0.12).toFixed(2) }));
      } else if (kind === 'metal' || kind === 'glow') {
        const id = `fan-g${++uid}`;
        const defs = svg('defs');
        defs.appendChild(kind === 'metal'
          ? grad('radialGradient', id, { r: 0.5, fx: 0.35, fy: 0.3 }, [[0, 'fan-gm-0'], [0.6, 'fan-gm-1'], [1, 'fan-gm-2']])
          : grad('radialGradient', id, { r: 0.5 }, [[0, 'fan-gg-0'], [0.6, 'fan-gg-1'], [1, 'fan-gg-2']]));
        s.appendChild(defs);
        const disc = svg('circle', { class: `fan-badge-disc fan-badge-${kind}`, cx: 50, cy: 50, r: r.toFixed(2) });
        disc.style.fill = `url(#${id})`;
        s.appendChild(disc);
        if (kind === 'metal') for (const k of [0.72, 0.42]) s.appendChild(svg('circle', { class: 'fan-badge-line', cx: 50, cy: 50, r: (r * k).toFixed(2) }));
      } else {
        if (kind === 'lobed') {
          // four lobes at the cap's edge, on the diagonals (Phanteks' cap), under the disc
          for (const a of [45, 135, 225, 315]) {
            const [x, y] = pt(r * 1.0, a);
            s.appendChild(svg('circle', { class: 'fan-badge-disc', cx: (50 + x).toFixed(2), cy: (50 + y).toFixed(2), r: (r * 0.34).toFixed(2) }));
          }
        }
        s.appendChild(svg('circle', { class: 'fan-badge-disc', cx: 50, cy: 50, r: r.toFixed(2) }));
        if (kind === 'ring') s.appendChild(svg('circle', { class: 'fan-badge-ring', cx: 50, cy: 50, r: (r * 0.86).toFixed(2) }));
        // the light centre where no name is written on the cap (the name takes its place)
        if (kind === 'dot' && !stickerShown(look, px)) s.appendChild(svg('circle', { class: 'fan-badge-dot', cx: 50, cy: 50, r: (r * 0.42).toFixed(2) }));
      }
      // a soft shine on the upper left (the light stays where it is: this layer doesn't turn)
      s.appendChild(svg('ellipse', { class: 'fan-shine', cx: (50 - rh * 0.32).toFixed(2), cy: (50 - rh * 0.42).toFixed(2), rx: (rh * 0.42).toFixed(2), ry: (rh * 0.2).toFixed(2),
        transform: `rotate(-32 ${(50 - rh * 0.32).toFixed(2)} ${(50 - rh * 0.42).toFixed(2)})` }));
      const lines = stickerShown(look, px) ? look.sticker : null;
      if (lines) {
        const long = Math.max(...lines.map((l) => l.length));
        const room = kind === 'plate' ? r * 0.7 : r;          // the square plate is narrower than the round badge
        const size = Math.min(2 * room * 0.9 / (long * 0.56), 2 * room * 0.78 / (lines.length * 1.02), 9);
        const t = svg('text', { class: 'fan-sticker-text', x: 50, 'text-anchor': 'middle', 'font-size': size.toFixed(2) });
        lines.forEach((l, i) => {
          const span = svg('tspan', { x: 50, y: (50 + (i - (lines.length - 1) / 2) * size * 1.02 + size * 0.36).toFixed(2) });
          span.textContent = l;
          t.appendChild(span);
        });
        s.appendChild(t);
      }
    }
    return s;
  }
  const stickerShown = (look, px) => !!(look && look.sticker && px >= STICKER_PX);

  /** A model's look as the wheel may use it: only known names and shapes, null without one (the neutral wheel) */
  function lookOf(l) {
    // nothing but «reverse» (a fan without a model or colours, mirrored): the neutral wheel
    if (!l || typeof l !== 'object' || Object.keys(l).every((k) => k === 'reverse')) return null;
    const c = (v) => pick(v, LOOK_COLOURS, null);
    const sticker = typeof l.sticker === 'string' && l.sticker.trim()
      ? l.sticker.split('\n').map((x) => x.trim().slice(0, 10)).filter(Boolean).slice(0, 3) : null;
    return { frame: c(l.frame), blades: c(l.blades), hub: c(l.hub) || c(l.blades), pads: c(l.pads), style: pick(l.style, STYLES, ''),
      shape: pick(l.shape, SHAPES, 'square'), vanes: clamp(Math.round(num(l.vanes, 0)), 0, 15), rim: l.rim === true,
      sticker: sticker && sticker.length ? sticker : null, sticker_colour: pick(l.sticker_colour, LOOK_COLOURS, 'black'),
      hub_size: typeof l.hub_size === 'number' && isFinite(l.hub_size) ? clamp(l.hub_size, 0.2, 0.6) : null,
      struts: clamp(Math.round(num(l.struts, 0)), 0, 24), reverse: l.reverse === true, hub_kind: pick(l.hub_kind, HUB_KINDS, 'sticker'), accent: pick(l.accent, LOOK_COLOURS, null) };
  }

  /** The still picture's speed (reduced motion): an arc round the opening, its length the speed */
  function arcSvg() {
    const s = svg('svg', { viewBox: '0 0 100 100', class: 'fan-arc', 'aria-hidden': 'true', focusable: 'false' });
    s.appendChild(svg('circle', { class: 'fan-arc-track', cx: 50, cy: 50, r: 47.5, pathLength: 100 }));
    s.appendChild(svg('circle', { class: 'fan-arc-bar', cx: 50, cy: 50, r: 47.5, pathLength: 100, transform: 'rotate(-90 50 50)', 'stroke-dasharray': '0 100' }));
    return s;
  }

  // Everything that moves (a wheel with its air, a zone's air) is a mover: its animations (transform and opacity only,
  // the browser's compositor turns them) run at one rate that glides to each new speed. All movers share one eye on the
  // screen, one ear on the tab and one on the user's motion setting: nothing runs off screen, in a hidden tab or with
  // reduced motion.
  const live = new Set();
  const reduce = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  const eye = window.IntersectionObserver ? new IntersectionObserver((seen) => {
    for (const e of seen) {
      const m = e.target.fanMover;
      if (!m) continue;
      if (!e.target.isConnected) { m.destroy(); continue; }        // taken off the page without destroy(): let it go
      m.seen = e.isIntersecting;
      m.apply();
    }
  }, { rootMargin: '40px' }) : null;
  const all = (fn) => { for (const m of [...live]) fn(m); };
  document.addEventListener('visibilitychange', () => all((m) => (m.el.isConnected ? m.apply() : m.destroy())));
  if (reduce.addEventListener) reduce.addEventListener('change', () => all((m) => m.mode()));

  /** an endless animation of one element, its clock at phase (0 … 1 of a pass), paused until a mover runs it */
  function loop(node, frames, phase) {
    if (!node.animate) return null;
    const a = node.animate(frames, { duration: 1000, iterations: Infinity });
    a.currentTime = (phase || 0) * 1000;
    a.pause();
    return a;
  }

  /**
   * A mover on host: parts [{ a: animation, k: its speed per turn, on(rate): runs at this rate, rows: [{ nodes, on(rate) }]
   * shown at this rate }].
   * rate = the wheel's turns a second (0 stands); glide(to) moves it there over GLIDE_MS while it is seen.
   */
  function mover(host) {
    const m = { el: host, seen: !eye, rate: 0, target: 0, parts: [], raf: 0, onMode: null };
    host.fanMover = m;
    /** run what is shown at this rate; while gliding (some), the air takes the new rate only every few frames */
    m.apply = (some) => {
      const go = m.seen && !document.hidden && !reduce.matches;
      for (const p of m.parts) {
        if (!p.a) continue;
        const on = m.rate > 0.005 && p.on(m.rate);
        for (const r of p.rows || []) {           // the streaks shown at this rate (none while it stands)
          const show = on && r.on(m.rate);
          if (r.shown !== show) { for (const n of r.nodes) n.style.visibility = show ? '' : 'hidden'; r.shown = show; }
        }
        if (on && go) {
          if ((!some || p.rotor) && Math.abs(p.a.playbackRate - m.rate * p.k) > 1e-4) p.a.playbackRate = m.rate * p.k;
          if (p.a.playState !== 'running') p.a.play();
        } else if (p.a.playState === 'running') {
          p.a.pause();
        }
      }
    };
    m.glide = (to) => {
      m.target = to;
      cancelAnimationFrame(m.raf);
      if (reduce.matches || !m.seen || document.hidden || Math.abs(to - m.rate) < 0.005) {
        m.rate = to;
        m.apply();
        return;
      }
      const from = m.rate, t0 = performance.now();
      let frame = 0;
      const step = (now) => {
        const k = Math.min(1, (now - t0) / GLIDE_MS);
        m.rate = from + (to - from) * (1 - Math.pow(1 - k, 3));
        m.apply(k < 1 && ++frame % 4 !== 0);
        if (k < 1) m.raf = requestAnimationFrame(step);
      };
      m.raf = requestAnimationFrame(step);
    };
    m.mode = () => {
      if (reduce.matches) { cancelAnimationFrame(m.raf); m.rate = m.target; }
      if (m.onMode) m.onMode();
      m.apply();
    };
    /** drop the parts named by the test (all without one), their animations ended */
    m.drop = (test) => {
      m.parts = m.parts.filter((p) => {
        if (test && !test(p)) return true;
        if (p.a) p.a.cancel();
        return false;
      });
    };
    m.destroy = () => {
      cancelAnimationFrame(m.raf);
      m.drop();
      if (eye) eye.unobserve(host);
      live.delete(m);
      host.fanMover = null;
    };
    live.add(m);
    if (eye) eye.observe(host);
    return m;
  }

  // ---------------------------------------------------------------------------------------------------- the air
  const SIDES = ['left', 'right', 'top', 'bottom'];
  const FLOWS = ['in', 'out'];
  const AXIS = { left: ['x', -1], right: ['x', 1], top: ['y', -1], bottom: ['y', 1] };
  const tr = (axis, v) => (axis === 'x' ? `translateX(${v}%)` : `translateY(${v}%)`);
  /**
   * A stream of air in box: each streak ([across %, phase 0…1]) a small element of its own sliding along the axis the way
   * the air goes, fading in and out (transform and opacity: the compositor's work). Small layers on purpose: one strip
   * the stream wide, or a mask fading its ends, cost two to four times as much in Chrome (measured 2026-11-14). Its pass
   * runs from `from` to `to` % of its own length; k = passes a second per turn of the wheel. The faster the air, the more
   * streaks show (at least `least`); a hidden one rests.
   */
  function stream(m, box, axis, sign, rows, k, least, from, to, peak, hold) {
    const [a, b] = sign > 0 ? [from, to] : [to, from];
    const mid = hold ? [{ opacity: peak, offset: 0.15 }, { opacity: peak, offset: 0.85 }] : [{ opacity: peak, offset: 0.3 }];
    const frames = [{ transform: tr(axis, a), opacity: 0 }, ...mid, { transform: tr(axis, b), opacity: 0 }];
    rows.forEach(([across, phase], i) => {
      const s = el('span', 'fan-streak');
      s.style.setProperty('--fan-at', across + '%');
      box.appendChild(s);
      const on = (rate) => i < Math.max(least, Math.ceil(rows.length * Math.pow(Math.min(1, rate / FAST), 1.4)));
      m.parts.push({ air: true, a: loop(s, frames, phase), k, on, rows: [{ nodes: [s], shown: true, on }] });
    });
  }

  /**
   * A wheel's air: up to four fine streaks on its outside (side), leaving the wheel (out, and without a flow) or coming
   * to it (in); the faster it turns, the more of them and the quicker; none while it stands; a BIOS fan's calmer.
   */
  const STREAKS = [[24, 0], [72, 0.5], [46, 0.25], [88, 0.75]];          // across %, phase
  function wheelAir(m, box, side, flow, calm) {
    m.drop((p) => p.air);
    const old = box.querySelector('.fan-air');
    if (old) old.remove();
    if (!side) return;
    const [axis, toward] = AXIS[side];
    const air = el('div', `fan-air fan-air-${side} fan-air-${axis}${calm ? ' fan-air-calm' : ''}`);
    air.setAttribute('aria-hidden', 'true');
    // a streak is 45 % of the stream long: from -40 % to 180 % of itself it crosses it
    stream(m, air, axis, flow === 'in' ? -toward : toward, STREAKS.slice(0, calm ? 2 : 4), calm ? 1.0 : 1.7, 1, -40, 180, calm ? 0.6 : 0.9, false);
    box.appendChild(air);
  }

  function wheel(fan) {
    styles();
    let f = {};
    const box = el('div', 'fan-box');
    const rotor = el('div', 'fan-rotor');
    const badge = el('span', 'fan-badge');
    const arc = arcSvg();
    const root = el('figure', 'fan-wheel');
    const cap = el('figcaption', 'fan-cap');
    const label = el('span', 'fan-label'), sub = el('span', 'fan-sub');
    cap.append(label, sub);
    let frame = frameSvg('square', 120, 0, 0.3), front = frontSvg(null, 120, 0);
    // the turning part in a box of its own that clips it (2026-11-20, the owner's recordings: a turning square's corners
    // reached past the wheel and, near a page's edge, made its scrollbars twitch): nothing that turns changes a page's size
    const spin = el('div', 'fan-spin');
    spin.appendChild(rotor);
    box.append(frame, spin, front, arc, badge);
    root.append(box, cap);
    let drawn = '', aired = '', framed = '', fronted = '', painted = '';
    let fast = false;                // turning more than slowly: the struts behind go (see FAST_ON)
    const m = mover(root);
    const w = { el: root, mover: m };
    root.fanWheel = w;
    m.onMode = () => root.classList.toggle('fan-still', !!reduce.matches);

    w.update = (next) => {
      f = Object.assign({}, f, next || {});
      const mm = clamp(Math.round(num(f.mm, 120)), 40, 200);
      const look = lookOf(f.look);
      const blades = clamp(Math.round(num(f.blades, (look && STYLE_BLADES[look.style]) || 7)), 5, 11);
      const state = pick(f.state, STATES, 'run');
      const px = Math.round(num(f.px, pxOf(mm)));
      const colour = pick(f.colour, COLOURS, 'auto');
      // reverse blades: the fan's own word, else the model's (a look holding only «reverse» counts too)
      const reverse = typeof f.reverse === 'boolean' ? f.reverse : !!(f.look && typeof f.look === 'object' && f.look.reverse === true);
      const own = !!(look && colour === 'auto');           // the model paints its wheel unless the user chose a colour
      root.className = `fan-wheel fan-c-${colour} fan-s-${state}` + (look ? ' fan-look' : '') + (own ? ' fan-look-wheel' : '')
        + (reduce.matches ? ' fan-still' : '') + (f.caption === 'right' || f.caption === 'left' ? ` fan-cap-${f.caption}` : '')
        + (f.air !== false && f.caption !== 'right' && f.caption !== 'left' ? ` fan-airy-${pick(f.side, SIDES, f.flow === 'in' ? 'left' : 'right')}` : '')
        + (reverse ? ' fan-reverse' : '') + (f.cls ? ' ' + f.cls : '');
      root.style.setProperty('--fan-px', px + 'px');
      const style = look ? look.style : '';
      const sticker = stickerShown(look, px);
      const rim = !!(look && look.rim);
      const size = look ? look.hub_size : null;
      if (drawn !== `${mm}/${blades}/${style}/${sticker}/${rim}/${size}/${reverse}`) {      // the shape only when it changed: the turning goes on
        drawn = `${mm}/${blades}/${style}/${sticker}/${rim}/${size}/${reverse}`;
        rotor.replaceChildren(rotorSvg(mm, blades, style, sticker, rim, size, reverse));
        rotor.style.inset = (50 - openOf(mm)).toFixed(2) + '%';         // the blades fill the opening (a small fan's is narrower)
      }
      const shape = look ? look.shape : 'square';
      const struts = (look && look.struts) || 4;          // every fan has its struts: where none were seen, the usual four
      const frameKey = `${shape}/${mm}/${struts}/${size}`;
      if (framed !== frameKey) { framed = frameKey; const n = frameSvg(shape, mm, struts, hubShare(mm, sticker, size)); frame.replaceWith(n); frame = n; }
      const frontKey = look ? `${mm}/${look.vanes}/${size}/${look.hub_kind}/${sticker ? look.sticker.join('|') : ''}` : '';
      if (fronted !== frontKey) { fronted = frontKey; const n = frontSvg(look, mm, px); front.replaceWith(n); front = n; }
      // the model's colours: named ones (fan-art.css makes each from the office's palette), the wheel's only when it is his
      // the user's colour on a model says «my copy is another colour than the standard one» (a black edition of a beige
      // fan): it paints the whole fan — frame, blades and hub —; the model keeps its shape, pads and name. «accent» stays
      // a mark on the wheel alone (the page's «this one runs now»).
      const edition = !!(look && colour !== 'auto' && colour !== 'accent');
      const paint = look ? { '--fan-frame': edition ? null : look.frame, '--fan-pad': look.pads, '--fan-tag': look.sticker_colour, '--fan-accent': look.accent,
        '--fan-blade': own ? look.blades : null, '--fan-hub': own ? look.hub : null } : {};
      const paintKey = JSON.stringify(paint) + (look ? look.hub_kind : '');
      if (painted !== paintKey) {
        painted = paintKey;
        for (const v of ['--fan-frame', '--fan-pad', '--fan-tag', '--fan-accent', '--fan-blade', '--fan-hub']) {
          if (paint[v]) root.style.setProperty(v, `var(--fan-k-${paint[v]})`); else root.style.removeProperty(v);
        }
        if (look) root.style.setProperty('--fan-tag-ink', DARK.includes(look.sticker_colour) && !['metal', 'glow'].includes(look.hub_kind) ? 'var(--gray-100)' : 'var(--gray-800)');
        else root.style.removeProperty('--fan-tag-ink');
      }
      if (!m.parts.some((p) => p.rotor)) {
        // counter-clockwise, as a fan turns seen from its open side — a reverse-blade one too (only its blades are mirrored)
        m.parts.unshift({ rotor: true, a: loop(rotor, [{ transform: 'rotate(0turn)' }, { transform: 'rotate(-1turn)' }], 0), k: 1, on: () => true });
      }
      // the air: on the side given (default: right, or left for air coming in), none with air: false
      const flow = pick(f.flow, FLOWS, null);
      const side = f.air === false || state === 'empty' ? null : pick(f.side, SIDES, flow === 'in' ? 'left' : 'right');
      const airKey = `${side}/${flow}/${state === 'bios'}`;
      if (aired !== airKey) { aired = airKey; wheelAir(m, box, side, flow, state === 'bios'); }
      label.textContent = text(f.label);
      sub.textContent = text(f.sub);
      label.hidden = !f.label;
      sub.hidden = !f.sub;
      badge.textContent = text(f.badge);
      badge.hidden = !f.badge;
      if (f.title) root.title = f.title; else root.removeAttribute('title');
      if (f.id != null) root.dataset.id = f.id;
      const rpm = state === 'stopped' || state === 'unknown' || state === 'empty' ? 0 : num(f.rpm, 0);
      const max = num(f.max, 0) > 0 ? f.max : 2000;
      const share = clamp(rpm / max, 0, 1);
      arc.lastChild.setAttribute('stroke-dasharray', `${(share * 100).toFixed(1)} 100`);
      arc.lastChild.setAttribute('visibility', share > 0 ? 'visible' : 'hidden');     // a round cap would leave a dot at 0
      // 2026-11-20 (the owner, watching his fans: «die Hintergrundstreben … stören, aber nur wenn sie drehen, weil einem dann
      // schwindlig wird»): once the wheel turns more than slowly, what stands behind the blades (struts, a grille) fades
      // out and the blades' shading calms to an even tone; standing or slow, the full drawing. A step with a gap
      // (FAST_ON / FAST_OFF) so a speed near the line never flickers it; the speed the picture turns at, not the rpm.
      const rate = turns(rpm, f.min, f.max);
      fast = fast ? rate > FAST_OFF : rate > FAST_ON;
      root.classList.toggle('fan-fast', fast);
      m.glide(rate);
      return w;
    };
    w.destroy = () => { m.destroy(); root.fanWheel = null; };
    w.update(fan);
    return w;
  }

  // ------------------------------------------------------------------------------------------- the server picture
  /** a heat source's mark: a small drawing per kind (no words) */
  const KIND_PATHS = {
    disk: 'M3 2h10v12H3z M8 9.5a2.5 2.5 0 1 0 0.01 0z',
    nvme: 'M1 5h14v6H1z M3 7h2v2H3z M7 7h2v2H7z M11 7h2v2h-2z',
    cpu: 'M4 4h8v8H4z M6 1v3 M10 1v3 M6 12v3 M10 12v3 M1 6h3 M1 10h3 M12 6h3 M12 10h3',
    ram: 'M1 5h14v5H1z M3 10v2 M6 10v2 M10 10v2 M13 10v2 M4 7h2 M10 7h2',
    board: 'M2 2h12v12H2z M5 5h3v3H5z M10 5v6 M5 11h3',
    gpu: 'M1 4h14v8H1z M8 8a2.5 2.5 0 1 0 0.01 0z M3 12v2',
    other: 'M8 2v8 M8 10a2.5 2.5 0 1 0 0.01 0z',
  };
  function kindIcon(kind) {
    const s = svg('svg', { viewBox: '0 0 16 16', class: 'fan-kind', 'aria-hidden': 'true', focusable: 'false' });
    s.appendChild(svg('path', { d: KIND_PATHS[kind] || KIND_PATHS.other }));
    return s;
  }
  /** the zone's warmest source: the caller's, else the highest temperature (asleep and unknown left out) */
  function warmestOf(zone) {
    const list = Array.isArray(zone.sources) ? zone.sources : [];
    if (zone.warmest != null && list.some((s) => s.id === zone.warmest)) return zone.warmest;
    let best = null;
    for (const s of list) if (!s.asleep && typeof s.temp === 'number' && (!best || s.temp > best.temp)) best = s;
    return best ? best.id : null;
  }

  // The zone as a piece of a case: its walls a frame, the fans on the wall they sit in (place), the heat sources between
  // them, the air drifting through from the intake to the exhaust. A fan without flow: front and bottom take air in,
  // rear and top let it out (the usual case). On a phone the zone stands upright: front fans on the top wall, rear ones on
  // the bottom wall, the air from top to bottom. A fan on the CPU or inside the case sits among the heat sources, its air
  // going on toward the rear; it doesn't decide which way the zone's air goes.
  const narrow = window.matchMedia ? window.matchMedia('(max-width:640px)') : { matches: false };
  const WALL = { wide: { front: 'left', rear: 'right', top: 'top', side: 'top', bottom: 'bottom' },
    tall: { front: 'top', rear: 'bottom', top: 'top', side: 'top', bottom: 'bottom' } };
  const flowAt = (fan, place) => pick(fan.flow, FLOWS, place === 'front' || place === 'bottom' ? 'in' : 'out');
  /** the zone's air: [axis, sign] from what its fans take in and let out (each fan pushes along its wall's normal) */
  function zoneWay(fans, wall) {
    let x = 0, y = 0;
    for (const fan of fans) {
      const place = pick(fan.place, PLACES, 'front');
      if (INSIDE.includes(place)) continue;
      const [axis, toward] = AXIS[wall[place]];
      const v = flowAt(fan, place) === 'out' ? toward : -toward;
      if (axis === 'x') x += v; else y += v;
    }
    if (!x && !y) return wall === WALL.tall ? ['y', 1] : ['x', 1];
    return Math.abs(x) >= Math.abs(y) ? ['x', x > 0 ? 1 : -1] : ['y', y > 0 ? 1 : -1];
  }
  /** how fast the zone's air goes: the mean of its fans' pictures (standing ones count 0, a BIOS fan's at half) */
  function zoneRate(fans) {
    if (!fans.length) return 0;
    let sum = 0;
    for (const fan of fans) {
      const state = pick(fan.state, STATES, 'run');
      if (state === 'stopped' || state === 'unknown') continue;
      sum += turns(num(fan.rpm, 0), fan.min, fan.max) * (state === 'bios' ? 0.5 : 1);
    }
    return sum / fans.length;
  }
  const ZONE_STREAKS = [[14, 0], [60, 0.55], [36, 0.3], [82, 0.8], [24, 0.15], [70, 0.65], [48, 0.42]];
  function zoneAir(m, layer, axis, sign) {
    m.drop();
    layer.replaceChildren();
    layer.className = `fan-flow fan-flow-${axis}`;
    // a streak is 20 % of the zone long: from -110 % to 560 % of itself it crosses it
    stream(m, layer, axis, sign, ZONE_STREAKS, 0.32, 2, -110, 560, 1, true);
  }

  /** Masonry: each card (its height) into the column that is shortest so far — ties (within a pixel) the leftmost, so the
      first ones stand left to right; gap: the space between two cards of a column → the column (0 … n-1) of each card */
  function masonry(heights, n, gap) {
    const cols = Math.max(1, Math.floor(num(n, 1)));
    const sum = new Array(cols).fill(0);
    const g = Math.max(0, num(gap, 0));
    return (Array.isArray(heights) ? heights : []).map((h) => {
      let c = 0;
      for (let i = 1; i < cols; i++) if (sum[i] < sum[c] - 1) c = i;
      sum[c] += (sum[c] > 0 ? g : 0) + Math.max(0, num(h, 0));
      return c;
    });
  }

  function server(picture, opts) {
    styles();
    const o = opts || {};
    const tx = Object.assign({ temp: (t) => String(t), asleep: '', warmest: '', none: '' }, o.texts || {});
    const px = num(o.px, 46);
    const root = el('div', 'fan-server');
    let wheels = new Map(), flows = new Map(), last = picture;
    // the columns (opts.stacks): which zone stands in which, kept until the zones, their number of columns or the width change
    const stacked = typeof o.stacks === 'function';
    let boxes = [], laid = { key: '', at: new Map() }, width = 0;

    function chip(s, warm) {
      const c = el('span', `fan-src fan-k-${pick(s.kind, KINDS, 'other')}`);
      const t = typeof s.temp === 'number' ? s.temp : null;
      const lim = num(s.limit, null);
      if (lim != null && t != null) c.classList.add(t >= lim ? 'fan-hot' : t >= lim - 5 ? 'fan-warm' : 'fan-cool');
      if (s.asleep) c.classList.add('fan-asleep');
      if (warm) c.classList.add('fan-warmest');
      if (s.id != null) c.dataset.id = s.id;
      c.append(kindIcon(s.kind), el('span', 'fan-src-name', text(s.label)));
      c.appendChild(el('span', 'fan-src-temp', t != null ? tx.temp(t) : s.asleep ? tx.asleep : '–'));
      if (s.sub) c.appendChild(el('span', 'fan-src-sub', text(s.sub)));
      const tip = [s.title, warm ? tx.warmest : ''].filter(Boolean).join(' · ');
      if (tip) c.title = tip;
      if (warm && tx.warmest) c.setAttribute('aria-label', `${text(s.label)} ${t != null ? tx.temp(t) : ''} · ${tx.warmest}`);
      return c;
    }

    function draw(p) {
      last = p;
      const wall = narrow.matches ? WALL.tall : WALL.wide;
      const keep = new Map(), keepFlows = new Map();
      root.replaceChildren();
      boxes = [];
      const zones = Array.isArray(p && p.zones) ? p.zones : [];
      zones.forEach((z, zi) => {
        const zid = z.id != null ? String(z.id) : String(zi);
        const fans = Array.isArray(z.fans) ? z.fans : [];
        const box = el('section', 'fan-zone');
        box.dataset.id = zid;
        const head = el('header', 'fan-zone-head');
        head.appendChild(el('h4', 'fan-zone-name', text(z.name)));
        if (z.note) head.appendChild(el('span', 'fan-zone-note', text(z.note)));
        box.appendChild(head);
        const area = el('div', 'fan-zone-area');
        // the air first: behind the walls' fans and the chips
        let fl = flows.get(zid);
        if (!fl || !fl.m.el.fanMover) {
          const layer = el('div', 'fan-flow');
          layer.setAttribute('aria-hidden', 'true');
          fl = { layer, m: mover(layer), way: '' };
        }
        flows.delete(zid);
        keepFlows.set(zid, fl);
        const [axis, sign] = zoneWay(fans, wall);
        if (o.air === false) { fl.m.drop(); fl.layer.replaceChildren(); fl.way = ''; } else if (fl.way !== `${axis}${sign}`) { fl.way = `${axis}${sign}`; zoneAir(fl.m, fl.layer, axis, sign); }
        area.appendChild(fl.layer);
        const sides = {};
        for (const w of SIDES) {
          sides[w] = el('div', `fan-side fan-wall-${w}`);
          area.appendChild(sides[w]);
        }
        const mid = el('div', 'fan-heat');
        area.appendChild(mid);
        const inner = el('div', 'fan-inner');
        fans.forEach((fan, fi) => {
          const key = `${zid}/${fan.id != null ? fan.id : fi}`;
          const place = pick(fan.place, PLACES, 'front');
          const inside = INSIDE.includes(place);
          const side = inside ? wall.rear : wall[place];
          const look = Object.assign({ px: o.sized ? sizedPx(px, fan.mm) : px }, fan, { side, flow: inside ? 'out' : flowAt(fan, place), caption: inside || side !== 'right' ? 'right' : 'left' },
            o.air === false ? { air: false } : {});
          let w = wheels.get(key);
          if (w && w.el.fanWheel) w.update(look); else w = wheel(look);
          wheels.delete(key);
          keep.set(key, w);
          (inside ? inner : sides[side]).appendChild(w.el);
        });
        if (inner.childElementCount) mid.appendChild(inner);
        for (const w of SIDES) {
          if (sides[w].childElementCount) area.classList.add(`fan-has-${w}`); else sides[w].remove();
        }
        const warm = warmestOf(z);
        const list = Array.isArray(z.sources) ? z.sources : [];
        if (!list.length && tx.none) mid.appendChild(el('span', 'fan-src-none', tx.none));
        for (const s of list) mid.appendChild(chip(s, s.id != null && s.id === warm));
        box.appendChild(area);
        root.appendChild(box);
        boxes.push({ zid, box, aside: typeof o.aside === 'function' && !!o.aside(z) });
        fl.m.glide(zoneRate(fans));
      });
      for (const w of wheels.values()) w.destroy();      // fans and zones that are gone
      for (const f of flows.values()) f.m.destroy();
      wheels = keep;
      flows = keepFlows;
      if (stacked) lay(false);
    }
    /** The zones into their columns: measured (all in the first column, at its width) when asked or when the zones or the
        number of columns changed; else each where it stood. Not on the page yet (no height): in reading order, one per
        column, measured once it is there (the watch below) */
    function lay(measure) {
      const n = Math.max(1, Math.floor(num(o.stacks(), 1)));
      const main = boxes.filter((b) => !b.aside), aside = boxes.filter((b) => b.aside).map((b) => b.box);
      const key = `${n}|${main.map((b) => b.zid).join('\u0001')}`;
      const stacks = Array.from({ length: n }, () => el('div', 'fan-stack'));
      root.classList.add('fan-stacked');
      root.replaceChildren(...stacks, ...aside);
      if (measure || key !== laid.key) {
        for (const b of main) stacks[0].appendChild(b.box);
        const hs = main.map((b) => b.box.getBoundingClientRect().height);
        const known = hs.length > 0 && hs.every((h) => h > 0);
        const gap = known && window.getComputedStyle ? parseFloat(window.getComputedStyle(stacks[0]).rowGap) || 0 : 0;
        const cols = known ? masonry(hs, n, gap) : main.map((b, i) => i % n);
        laid = { key: known ? key : '', at: new Map(main.map((b, i) => [b.zid, cols[i]])) };
      }
      for (const b of main) stacks[Math.min(n - 1, laid.at.has(b.zid) ? laid.at.get(b.zid) : 0)].appendChild(b.box);
    }
    // the width changed (a window resized, the page's breakpoints) or the picture just came onto the page: placed anew
    const watch = stacked && window.ResizeObserver ? new ResizeObserver(() => {
      const w = Math.round(root.getBoundingClientRect().width);
      if (!w || (w === width && laid.key)) return;
      width = w;
      lay(true);
    }) : null;
    if (watch) watch.observe(root);
    const turn = () => draw(last);                       // phone ↔ desk: the zones stand up or lie down
    if (narrow.addEventListener) narrow.addEventListener('change', turn);
    draw(picture);
    return {
      el: root,
      update: (p) => draw(p),
      destroy() {
        for (const w of wheels.values()) w.destroy();
        for (const f of flows.values()) f.m.destroy();
        wheels.clear();
        flows.clear();
        if (narrow.removeEventListener) narrow.removeEventListener('change', turn);
        if (watch) watch.disconnect();
      },
    };
  }

  // ------------------------------------------------------------------------------------------- the curve editor
  const PL = 46, PR = 14, PT = 14, PB = 32;     // the chart's room for its scales; its size is the size it is shown at

  function curve(opts) {
    styles();
    const o = Object.assign({ unit: 'percent', tMin: 20, tMax: 80 }, opts || {});
    const rpm = o.unit === 'rpm';
    const fan = Object.assign({ mm: 120, blades: 7 }, o.fan || {});
    const vMin = num(o.vMin, 0), vMax = num(o.vMax, rpm ? num(fan.max, 2000) : 100);
    const tMin = num(o.tMin, 20), tMax = num(o.tMax, 80);
    const vStep = rpm ? 10 : 1;
    const tx = Object.assign({ axisT: '', axisV: '', tickT: (t) => String(t), tickV: (v) => String(v),
      point: () => '', value: (t, v) => `${t} ${v}`, readout: () => '', floor: '', now: '',
      label: null, field: (i) => String(i + 1), fieldT: () => '', fieldV: () => '', unitT: '', unitV: '' }, o.texts || {});
    let pts = [];
    let W = 600, H = 300;

    const x = (t) => PL + (t - tMin) / (tMax - tMin) * (W - PL - PR);
    const y = (v) => PT + (1 - (v - vMin) / (vMax - vMin)) * (H - PT - PB);
    const tAt = (px) => tMin + (px - PL) / (W - PL - PR) * (tMax - tMin);
    const vAt = (py) => vMin + (1 - (py - PT) / (H - PT - PB)) * (vMax - vMin);
    const snapV = (v) => clamp(Math.round(v / vStep) * vStep, vMin, vMax);
    const snapT = (t) => clamp(Math.round(t), tMin, tMax);
    /** the curve's value at a temperature: flat before the first and after the last point, straight between them */
    function valueAt(t) {
      if (!pts.length) return vMin;
      if (t <= pts[0].t) return pts[0].v;
      for (let i = 1; i < pts.length; i++) {
        if (t <= pts[i].t) {
          const a = pts[i - 1], b = pts[i];
          return a.v + (b.v - a.v) * (t - a.t) / ((b.t - a.t) || 1);
        }
      }
      return pts[pts.length - 1].v;
    }
    /** the fan's rpm at a value: rpm as it is; a percent through the fan's table, else percent of max, never under min */
    function rpmOf(v) {
      if (rpm) return v;
      if (typeof o.rpmAt === 'function') return o.rpmAt(v);
      if (v <= 0) return 0;
      const max = num(fan.max, 2000);
      return Math.max(num(fan.min, 0), max * v / 100);
    }
    const minPts = Math.max(2, num(o.minPoints, 2)), maxPts = Math.max(minPts, num(o.maxPoints, 6));
    /**
     * Point i to (t, v) as the hand puts it (2026-11-21, the owner): within the chart — its edges leave room for the points
     * on either side, a degree each — and the points it would pass pushed along: after it at least 1 °C further right
     * and never lower, before it at least 1 °C further left and never higher. Returns the points that moved with it.
     */
    function push(i, t, v) {
      const n = pts.length;
      t = clamp(snapT(t), tMin + i, tMax - (n - 1 - i));
      v = snapV(v);
      pts[i] = { t, v };
      const moved = [];
      for (let j = i + 1; j < n; j++) {
        const q = { t: Math.max(pts[j].t, pts[j - 1].t + 1), v: Math.max(pts[j].v, pts[j - 1].v) };
        if (q.t !== pts[j].t || q.v !== pts[j].v) { pts[j] = q; moved.push(j); }
      }
      for (let j = i - 1; j >= 0; j--) {
        const q = { t: Math.min(pts[j].t, pts[j + 1].t - 1), v: Math.min(pts[j].v, pts[j + 1].v) };
        if (q.t !== pts[j].t || q.v !== pts[j].v) { pts[j] = q; moved.push(j); }
      }
      return moved.sort((a, b) => a - b);
    }
    /** a point added at (t, v) — on the curve's place for it, the others pushed as needed; false: no room or too many */
    function addAt(t, v) {
      if (pts.length >= maxPts) { noteSay(typeof tx.full === 'function' ? tx.full(maxPts) : ''); return false; }
      t = snapT(t);
      if (pts.some((p) => p.t === t)) return false;
      let i = pts.findIndex((p) => p.t > t);
      if (i < 0) i = pts.length;
      pts.splice(i, 0, { t, v: snapV(v) });
      push(i, t, v);
      noteSay(typeof tx.added === 'function' ? tx.added(i, pts.length) : '');
      return true;
    }
    /** point i removed — never below minPts */
    function removeAt(i) {
      if (pts.length <= minPts) { noteSay(typeof tx.few === 'function' ? tx.few(minPts) : ''); return false; }
      pts.splice(i, 1);
      noteSay(typeof tx.removed === 'function' ? tx.removed(i, pts.length) : '');
      return true;
    }
    const copy = () => pts.map((p) => ({ t: p.t, v: p.v }));
    /**
     * A curve is shown exactly as given (a preset's middle point may lie at 39.5 °C); once he changes it, it is his in
     * whole degrees and whole steps — every point, so what he sees is what is kept
     */
    function whole() {
      pts = pts.map((p) => ({ t: snapT(p.t), v: snapV(p.v) }));
      for (let i = 1; i < pts.length; i++) {
        if (pts[i].t <= pts[i - 1].t) pts[i].t = Math.min(tMax, pts[i - 1].t + 1);
        if (pts[i].v < pts[i - 1].v) pts[i].v = pts[i - 1].v;
      }
    }

    const root = el('div', 'fan-curve');
    const chart = el('div', 'fan-curve-chart');
    const side = el('div', 'fan-curve-side');
    const read = el('p', 'fan-curve-read');
    read.setAttribute('aria-live', 'polite');
    const s = svg('svg', { viewBox: `0 0 ${W} ${H}`, class: 'fan-curve-svg' });   // its size set by fitSize()
    chart.appendChild(s);
    const wh = o.wheel === false ? null : wheel(Object.assign({}, fan, { px: num(fan.px, 96), rpm: 0, state: 'run', air: false }));
    if (wh) side.append(wh.el, read); else side.append(read);
    root.append(chart, side);
    if (!wh) root.classList.add('fan-curve-nowheel');
    if (rpm) root.classList.add('fan-curve-rpm');
    const locked = o.locked === true;
    if (locked) root.classList.add('fan-curve-locked');
    if (tx.axisT) chart.appendChild(el('span', 'fan-curve-axis fan-curve-axis-t', tx.axisT));
    if (tx.axisV) chart.appendChild(el('span', 'fan-curve-axis fan-curve-axis-v', tx.axisV));

    const grid = svg('g', { class: 'fan-curve-grid' });
    const area = svg('path', { class: 'fan-curve-area' });
    const line = svg('polyline', { class: 'fan-curve-line' });
    const eff = svg('polyline', { class: 'fan-curve-eff' });
    const ends = svg('g', { class: 'fan-curve-ends' });
    const marks = svg('g', { class: 'fan-curve-marks' });
    const cross = svg('line', { class: 'fan-curve-cross', y1: PT, y2: H - PB, visibility: 'hidden' });
    const labels = svg('g', { class: 'fan-curve-labels' });
    const dots = svg('g', { class: 'fan-curve-dots' });
    const othersG = svg('g', { class: 'fan-curve-others' });       // o.others: the other curves of the same chart, faded
    const live = svg('g', { class: 'fan-curve-live' });            // o.marks: where each of them stands right now
    s.append(grid, othersG, area, line, eff, ends, marks, live, cross, labels, dots);
    // each point typed exactly (o.fields): a row per point under the chart — its degrees and its value as numbers (a fixed
    // curve has none: nothing there to type, its values are the labels beside its dots)
    const fieldsBox = o.fields && !locked ? el('div', 'fan-curve-fields') : null;
    if (fieldsBox) root.appendChild(fieldsBox);
    // «+ Punkt» (2026-11-21): a point in the middle of the widest span — the keyboard's way to what a double click does
    const addRow = fieldsBox ? el('div', 'fan-curve-addrow') : null;
    const addBtn = addRow ? el('button', 'fan-curve-add', tx.add || '+') : null;
    if (addRow) {
      fieldsBox.appendChild(addRow);
      if (addBtn) {
        addBtn.type = 'button';
        addRow.appendChild(addBtn);
        addBtn.addEventListener('click', () => {
          whole();
          let k = 0;
          for (let i = 1; i < pts.length; i++) if (pts[i].t - pts[i - 1].t > pts[k + 1].t - pts[k].t) k = i - 1;
          const a = pts[k], b = pts[k + 1];
          if (b.t - a.t < 2) { noteSay(typeof tx.full === 'function' && pts.length >= maxPts ? tx.full(maxPts) : ''); return; }
          const t = Math.round((a.t + b.t) / 2);
          if (addAt(t, a.v + (b.v - a.v) * (t - a.t) / (b.t - a.t))) { paint(); setTimeout(() => emit(o.onChange), 0); }
        });
      }
      if (tx.howto) addRow.appendChild(el('span', 'fan-curve-howto', tx.howto));
    }
    // 2026-11-20 (a typed 40 % shown as 30 without a word): a typed number the curve can't keep as typed — each point lies
    // between its neighbours, the curve only rises — says why in one line under the fields, gone with the next change
    const note = fieldsBox ? el('p', 'fan-curve-note') : null;
    if (note) { note.setAttribute('role', 'status'); note.hidden = true; root.appendChild(note); }
    const noteSay = (text) => { if (note) { note.textContent = text || ''; note.hidden = !text; } };
    let active = -1;                // the point dragged, focused or under the pointer: its label always shows

    function mark(cls, x1, y1, x2, y2, label, lx, ly, anchor) {
      marks.appendChild(svg('line', { class: cls, x1, y1, x2, y2 }));
      if (label) {
        const t = svg('text', { class: cls, x: lx, y: ly, 'text-anchor': anchor });
        t.textContent = label;
        marks.appendChild(t);
      }
    }
    /** the scales, the floor and the now mark: drawn at the chart's real size, so its text is the page's size */
    function frame() {
      grid.replaceChildren();
      marks.replaceChildren();
      s.setAttribute('viewBox', `0 0 ${W} ${H}`);
      cross.setAttribute('y2', H - PB);
      // the degrees as fine as their numbers have room (a disk's 25–55 °C: every 5 °C; a wide scale or a phone: 10 or 20),
      // and a small tick for every single degree where a degree is wide enough to aim at
      const perDeg = (W - PL - PR) / (tMax - tMin);
      const every = [1, 2, 5, 10, 20].find((n) => n * perDeg >= 42) || 20;
      if (every > 1 && perDeg >= 5) {
        for (let t = Math.ceil(tMin); t <= tMax; t++) grid.appendChild(svg('line', { class: 'fan-curve-minor', x1: x(t), x2: x(t), y1: H - PB, y2: H - PB + (t % 5 === 0 ? 6 : 3) }));
      }
      for (let t = Math.ceil(tMin / every) * every; t <= tMax; t += every) {
        grid.appendChild(svg('line', { x1: x(t), x2: x(t), y1: PT, y2: H - PB }));
        const lb = svg('text', { x: x(t), y: H - PB + 18, 'text-anchor': 'middle' });
        lb.textContent = tx.tickT(t);
        grid.appendChild(lb);
      }
      for (let k = 0; k <= 5; k++) {
        const v = vMin + (vMax - vMin) * k / 5;
        grid.appendChild(svg('line', { x1: PL, x2: W - PR, y1: y(v), y2: y(v) }));
        const lb = svg('text', { x: PL - 8, y: y(v) + 4, 'text-anchor': 'end' });
        lb.textContent = tx.tickV(rpm ? Math.round(v / 10) * 10 : Math.round(v));
        grid.appendChild(lb);
      }
      // the floor from where it counts (o.floorFrom: a fan that may stand stands left of it — 2026-11-21: the line «never under»
      // across the whole width contradicted the curve standing at 0 there)
      const fx = typeof o.floorFrom === 'number' ? x(clamp(o.floorFrom, tMin, tMax)) : PL;
      if (typeof o.floor === 'number') mark('fan-curve-floor', fx, y(o.floor), W - PR, y(o.floor), tx.floor, W - PR - 4, y(o.floor) - 5, 'end');
      if (typeof o.now === 'number' && o.now >= tMin && o.now <= tMax) {
        const right = x(o.now) > W * 0.7;      // near the right edge its words go to the left of the mark
        mark('fan-curve-now', x(o.now), PT, x(o.now), H - PB, tx.now, x(o.now) + (right ? -5 : 5), PT + 12, right ? 'end' : 'start');
      }
      // where each curve of the chart stands now (o.marks: {t, v, text, lead}): a dot on its curve with its words, the leading one bold
      live.replaceChildren();
      for (const m of Array.isArray(o.marks) ? o.marks : []) {
        if (typeof m.t !== 'number' || typeof m.v !== 'number' || m.t < tMin || m.t > tMax) continue;
        const mx = x(m.t), my = y(clamp(m.v, vMin, vMax));
        const g = svg('g', { class: `fan-curve-mark${m.lead ? ' lead' : ''}` });
        g.appendChild(svg('circle', { cx: mx, cy: my, r: m.lead ? 5 : 4 }));
        // (its words as the dot's tooltip: beside the dot they would lie on the points' own labels)
        if (m.text) { const tip = svg('title', {}); tip.textContent = m.text; g.appendChild(tip); }
        live.appendChild(g);
      }
    }
    /** a curve given as points [{t, v}] read at a temperature (flat beyond its ends) — the other curves of the chart */
    function readAt(list, t) {
      if (t <= list[0].t) return list[0].v;
      for (let i = 1; i < list.length; i++) {
        if (t <= list[i].t) { const a = list[i - 1], b = list[i]; return a.v + (b.v - a.v) * (t - a.t) / ((b.t - a.t) || 1); }
      }
      return list[list.length - 1].v;
    }
    function othersPaint() {
      othersG.replaceChildren();
      for (const other of Array.isArray(o.others) ? o.others : []) {
        const list = (Array.isArray(other.points) ? other.points : []).filter((p) => p && typeof p.t === 'number' && typeof p.v === 'number').sort((a, b) => a.t - b.t);
        if (list.length < 2) continue;
        const xy = [];
        for (let t = tMin; t <= tMax + 1e-6; t += 0.25) xy.push(`${x(t).toFixed(1)},${y(clamp(applied(readAt(list, t)), vMin, vMax)).toFixed(1)}`);
        othersG.appendChild(svg('polyline', { class: 'fan-curve-other', points: xy.join(' ') }));
      }
    }
    /** the value as the control applies it (o.apply: the fan's floor, its standstill) — the truth the chart draws bold */
    const applied = (v) => (typeof o.apply === 'function' ? o.apply(v) : v);
    let shownT = typeof o.now === 'number' ? o.now : null;
    function show(t) {
      const v = applied(valueAt(t)), r = Math.round(rpmOf(v));
      if (wh) wh.update({ rpm: r, state: r > 0 ? 'run' : 'stopped' });
      read.textContent = tx.readout(Math.round(t), rpm ? Math.round(v) : Math.round(v), r);
    }
    function paint() {
      const xy = pts.map((p) => `${x(p.t).toFixed(1)},${y(p.v).toFixed(1)}`);
      line.setAttribute('points', xy.join(' '));
      const first = pts[0], last = pts[pts.length - 1];
      if (typeof o.apply === 'function') {
        // what the fan really gets: the curve after its floor and its standstill, a step where it starts — drawn bold and
        // filled; the points' own line stays, thin, where he drags
        const exy = [];
        for (let t = tMin; t <= tMax + 1e-6; t += 0.25) exy.push(`${x(t).toFixed(1)},${y(applied(valueAt(t))).toFixed(1)}`);
        eff.setAttribute('points', exy.join(' '));
        line.setAttribute('class', 'fan-curve-line fan-curve-wish');
        area.setAttribute('d', `M${PL},${H - PB} L${exy.join(' L')} L${W - PR},${H - PB}Z`);
      } else area.setAttribute('d', `M${PL},${H - PB} L${PL},${y(first.v)} L${xy.join(' L')} L${W - PR},${y(last.v)} L${W - PR},${H - PB}Z`);
      ends.replaceChildren(svg('line', { x1: PL, x2: x(first.t), y1: y(first.v), y2: y(first.v) }),
        svg('line', { x1: x(last.t), x2: W - PR, y1: y(last.v), y2: y(last.v) }));
      pts.forEach((p, i) => {
        let g = dots.children[i];
        if (!g) {
          // a fixed curve: a small dot that marks the point, nothing to take hold of (no hit area, no handle's ring)
          g = svg('g', { class: locked ? 'fan-curve-fix' : 'fan-curve-pt', role: 'img' });
          if (locked) g.append(svg('circle', { class: 'fan-curve-fixdot', r: 3.5 }));
          else g.append(svg('circle', { class: 'fan-curve-hit', r: 18 }), svg('circle', { class: 'fan-curve-dot', r: 7 }));
          dots.appendChild(g);
        }
        g.dataset.i = i;
        g.setAttribute('transform', `translate(${x(p.t).toFixed(1)} ${y(p.v).toFixed(1)})`);
        g.setAttribute('aria-label', tx.point(i, pts.length));
        g.setAttribute('aria-description', tx.value(p.t, p.v));
      });
      while (dots.children.length > pts.length) dots.lastChild.remove();
      othersPaint();
      labelsPaint();
      fieldsPaint();
      show(shownT != null ? shownT : pts[Math.floor(pts.length / 2)].t);
    }
    /**
     * Each point's exact values beside it («43 °C · 31 %», texts.label): always where there is room (a label that would
     * lie on another is left out — the active point's never), above the point, under it at the chart's top; while a
     * point is dragged its label stands well clear of the finger
     */
    function labelsPaint() {
      labels.replaceChildren();
      if (typeof tx.label !== 'function') return;
      const hit = (p, q) => p.l < q.r && p.r > q.l && p.t < q.b && p.b > q.t;
      const dotsAt = pts.map((p) => ({ l: x(p.t) - 10, r: x(p.t) + 10, t: y(p.v) - 10, b: y(p.v) + 10 }));
      const taken = [];
      const order = pts.map((p, i) => i).sort((a, b) => (a === active ? -1 : b === active ? 1 : a - b));
      for (const i of order) {
        const p = pts[i], text = tx.label(p.t, p.v);
        const w = text.length * 6.7 + 12, h = 18;
        const px = x(p.t), py = y(p.v), held = !!drag && drag.i === i;
        const at = (l, t) => ({ l, r: l + w, t, b: t + h });
        // a curve only rises: up-left of a point and down-right of it nothing of the line lies — there first; then
        // above, then under it. While dragged: the same sides, well clear of the finger.
        const far = held ? 22 : 0;
        const places = [at(px - 10 - far - w, py - 6 - far - h), at(px + 10 + far, py + 6 + far), at(clamp(px - w / 2, PL, W - PR - w), py - 16 - 2 * far - h),
          at(px + 10 + far, py - 6 - far - h), at(clamp(px - w / 2, PL, W - PR - w), py + 14 + far)]
          .filter((k) => k.l >= PL - 2 && k.r <= W - PR + 2 && k.t >= 0 && k.b <= H - PB);
        const free = places.find((k) => !taken.some((q) => hit(k, { l: q.l - 4, r: q.r + 4, t: q.t - 2, b: q.b + 2 })) && !dotsAt.some((q, j) => j !== i && hit(k, q)));
        const box = free || (i === active ? places[0] : null);
        if (!box) continue;
        taken.push(box);
        const g = svg('g', { class: `fan-curve-label${i === active ? ' on' : ''}` });
        const words = svg('text', { x: box.l + w / 2, y: box.t + 13, 'text-anchor': 'middle' });
        words.textContent = text;
        g.append(svg('rect', { x: box.l, y: box.t, width: w, height: h, rx: 4 }), words);
        labels.appendChild(g);
      }
    }
    const activate = (i) => { if (i !== active) { active = i; labelsPaint(); } };
    /** the points as numbers to type: built once per point, a field he is typing in is never overwritten */
    function fieldsPaint() {
      if (!fieldsBox) return;
      while (fieldsBox.querySelectorAll('.fan-curve-field').length > pts.length) addRow.previousElementSibling.remove();
      pts.forEach((p, i) => {
        let row = fieldsBox.querySelectorAll('.fan-curve-field')[i];
        if (!row) {
          row = el('div', 'fan-curve-field');
          const mk = (which) => {
            const inp = document.createElement('input');
            inp.type = 'number';
            inp.inputMode = 'numeric';
            inp.className = 'fan-curve-input';
            inp.step = which === 't' ? 1 : vStep;
            inp.min = which === 't' ? tMin : vMin;
            inp.max = which === 't' ? tMax : vMax;
            inp.dataset.axis = which;
            inp.setAttribute('aria-label', which === 't' ? tx.fieldT(i) : tx.fieldV(i));
            inp.addEventListener('focus', () => { const k = +row.dataset.i; if (pts[k]) { shownT = pts[k].t; show(shownT); activate(k); } });
            inp.addEventListener('blur', () => activate(-1));
            inp.addEventListener('change', () => {
              const k = +row.dataset.i;
              if (!pts[k]) return;
              whole();
              const q = pts[k];
              const n = inp.value.trim() === '' ? NaN : Number(inp.value);
              let said = '';
              if (Number.isFinite(n)) {
                const moved = which === 't' ? push(k, n, q.v) : push(k, q.t, n);
                const want = which === 't' ? snapT(n) : snapV(n), got = which === 't' ? pts[k].t : pts[k].v;
                // only the chart's edge holds a typed number now (the others are pushed along) — said; else who moved with it
                if (want !== got && typeof tx.clamped === 'function') said = tx.clamped(k, which, want > got ? 'max' : 'min', null, got);
                else if (moved.length && typeof tx.pushed === 'function') said = tx.pushed(k, moved);
              }
              noteSay(said);
              inp.value = String(which === 't' ? pts[k].t : pts[k].v);       // as it counts: whole, between its neighbours
              shownT = pts[k].t;
              paint();
              // (after the focus has moved on: a page that draws itself anew on a change keeps the field he went to)
              setTimeout(() => emit(o.onChange), 0);
            });
            if (typeof o.onField === 'function') o.onField(inp, which);
            return inp;
          };
          row.append(el('span', 'fan-curve-field-name', ''), mk('t'), el('span', 'fan-curve-unit', tx.unitT), mk('v'), el('span', 'fan-curve-unit', tx.unitV));
          // without a pointer (2026-11-21): «×» takes this point away — a double click on it does the same
          const del = el('button', 'fan-curve-del', '×');
          del.type = 'button';
          del.addEventListener('click', () => { whole(); if (removeAt(+row.dataset.i)) { paint(); setTimeout(() => emit(o.onChange), 0); } });
          row.appendChild(del);
          fieldsBox.insertBefore(row, addRow);
        }
        row.dataset.i = i;
        row.firstChild.textContent = tx.field(i, pts.length);
        const del = row.querySelector('.fan-curve-del');
        if (del) { del.disabled = pts.length <= minPts; del.title = typeof tx.remove === 'function' ? tx.remove(i) : ''; del.setAttribute('aria-label', del.title); }
        row.querySelectorAll('input').forEach((inp) => {
          const want = String(Math.round((inp.dataset.axis === 't' ? p.t : p.v) * 10) / 10);      // (a derived curve's point may lie between degrees)
          if (document.activeElement !== inp && inp.value !== want) inp.value = want;
        });
      });
      if (addBtn) addBtn.disabled = pts.length >= maxPts;
    }
    const emit = (fn) => { if (typeof fn === 'function') fn(copy()); };

    /** the pointer's place in the chart's own units */
    function at(ev) {
      const r = s.getBoundingClientRect();
      return { px: (ev.clientX - r.left) / r.width * W, py: (ev.clientY - r.top) / r.height * H };
    }
    let drag = null;
    s.addEventListener('pointerdown', (ev) => {
      const g = ev.target.closest && ev.target.closest('.fan-curve-pt');
      if (!g || locked) return;
      ev.preventDefault();
      noteSay('');
      const i = +g.dataset.i;
      drag = { i, was: copy(), id: ev.pointerId };
      whole();
      active = i;
      labelsPaint();
      root.classList.add('fan-dragging');
      try { s.setPointerCapture(ev.pointerId); } catch (e) { /* a pointer already gone */ }
    });
    s.addEventListener('pointermove', (ev) => {
      const { px, py } = at(ev);
      const t = clamp(Math.round(tAt(px)), tMin, tMax);      // whole degrees: what the readout says is what the mark shows
      if (drag) {
        push(drag.i, tAt(px), vAt(py));
        drag.moved = true;
        shownT = pts[drag.i].t;
        paint();
        emit(o.onInput);
      } else {
        const over = ev.target.closest && ev.target.closest('.fan-curve-pt');
        activate(over ? +over.dataset.i : -1);
        shownT = t;
        show(t);
      }
      cross.setAttribute('x1', x(shownT));
      cross.setAttribute('x2', x(shownT));
      cross.setAttribute('visibility', 'visible');
    });
    // the point pressed and let go without moving: a double click or tap on it means that point (the drag captured the
    // pointer, so the click itself names the whole chart)
    let still = null;
    const end = (keep) => {
      if (!drag) return;
      still = keep && !drag.moved ? { i: drag.i, at: performance.now() } : null;
      const moved = !!drag.moved;
      if (!keep) pts = drag.was;
      drag = null;
      root.classList.remove('fan-dragging');
      paint();
      // (pressed and let go without moving: nothing changed — no redraw of the page between the two clicks of a double click)
      if (moved) emit(o.onChange);
    };
    s.addEventListener('pointerup', () => end(true));
    s.addEventListener('pointercancel', () => end(false));
    s.addEventListener('pointerleave', () => {
      if (drag) return;
      const f = document.activeElement && document.activeElement.closest ? document.activeElement.closest('.fan-curve-pt') : null;
      active = f && s.contains(f) ? +f.dataset.i : -1;
      cross.setAttribute('visibility', 'hidden');
      shownT = typeof o.now === 'number' ? o.now : null;
      paint();
    });
    /** a double click or tap: on a point it goes, elsewhere on the chart a point comes there (on the curve's line) */
    let twiceAt = -1e9;
    function twice(target, px, when) {
      // (a phone may send its own dblclick after a double tap: one of the two counts)
      if (locked || when - twiceAt < 500) return;
      twiceAt = when;
      const g = target && target.closest && target.closest('.fan-curve-pt');
      const on = g ? +g.dataset.i : still && performance.now() - still.at < 600 ? still.i : null;
      still = null;
      whole();
      const done = on !== null ? removeAt(on) : addAt(tAt(px), valueAt(snapT(tAt(px))));
      if (!done) return;
      active = -1;
      paint();
      emit(o.onChange);
    }
    s.addEventListener('dblclick', (ev) => { ev.preventDefault(); twice(ev.target, at(ev).px, ev.timeStamp); });
    // a double tap (touch, pen): two taps within 350 ms and a finger's width — a phone sends no dblclick for it
    let tap = null;
    s.addEventListener('pointerup', (ev) => {
      if (ev.pointerType === 'mouse') return;
      const { px, py } = at(ev), now = ev.timeStamp;
      if (tap && now - tap.at < 350 && Math.hypot(px - tap.px, py - tap.py) < 24) { tap = null; twice(ev.target, px, now); return; }
      tap = { at: now, px, py };
    });
    s.addEventListener('focusin', (ev) => {
      const g = ev.target.closest && ev.target.closest('.fan-curve-pt');
      if (g && pts[+g.dataset.i]) { shownT = pts[+g.dataset.i].t; show(shownT); activate(+g.dataset.i); }
    });
    s.addEventListener('focusout', () => { if (!drag) activate(-1); });

    /** the chart follows its width (a phone, a narrow column): drawn anew at the size it is shown */
    function fitSize() {
      const w = Math.round(s.parentNode ? chart.clientWidth - 16 : 0);
      if (w < 200 || w === W) return;
      W = w;
      H = Math.round(clamp(W * 0.45, 190, 320));
      frame();
      if (pts.length) paint();
    }
    const watch = window.ResizeObserver ? new ResizeObserver(fitSize) : null;
    if (watch) watch.observe(chart);
    frame();

    function set(points) {
      const list = (Array.isArray(points) ? points : [])
        .filter((p) => p && typeof p.t === 'number' && typeof p.v === 'number')
        .map((p) => ({ t: clamp(p.t, tMin, tMax), v: clamp(p.v, vMin, vMax) }))      // as given: whole only once he changes it (whole())
        .sort((a, b) => a.t - b.t);
      pts = [];
      for (const p of list) {
        if (pts.length && p.t <= pts[pts.length - 1].t) continue;
        pts.push({ t: p.t, v: pts.length ? Math.max(p.v, pts[pts.length - 1].v) : p.v });
      }
      if (pts.length < 2) pts = [{ t: tMin + 10, v: snapV(vMin + (vMax - vMin) * 0.3) }, { t: tMax - 10, v: vMax }];
      paint();
    }
    set(o.points);
    /** what moves while the page is open: the «now» mark, the other curves, where each stands — drawn anew, the points untouched */
    function liveSet(more) {
      const m = more || {};
      if ('now' in m) o.now = m.now;
      if ('nowText' in m) tx.now = m.nowText || '';
      if ('marks' in m) o.marks = m.marks;
      if ('others' in m) o.others = m.others;
      frame();
      if (!pts.length) return;
      othersPaint();
      // (nobody pointing at the chart or holding a point: the readout follows «now»)
      if (!drag && active === -1 && cross.getAttribute('visibility') === 'hidden') {
        shownT = typeof o.now === 'number' ? o.now : null;
        show(shownT != null ? shownT : pts[Math.floor(pts.length / 2)].t);
      }
    }
    return { el: root, set, points: copy, valueAt, live: liveSet, destroy() { if (wh) wh.destroy(); if (watch) watch.disconnect(); } };
  }

  // ------------------------------------------------------------------------------------------- the catalogue
  function catalog(url) {
    const href = url || (ME ? ME.replace(/fan-art\.js(\?.*)?$/, (m, q) => `fans-catalog.json${q || ''}`) : 'fans-catalog.json');
    return fetch(href, { credentials: 'same-origin' }).then((r) => {
      if (!r.ok) throw new Error(`fans-catalog.json: ${r.status}`);
      return r.json();
    });
  }

  const SIZES = [40, 50, 60, 70, 80, 92, 120, 140, 160, 180, 200];
  function picker(opts) {
    styles();
    const o = opts || {};
    const tx = Object.assign({ brand: '', model: '', other: '', choose: '', size: '', blades: '', mm: (n) => String(n),
      option: (f) => f.model, facts: () => '' }, o.texts || {});
    // a model, or a maker's typical look in a size (generic: no model name)
    const fans = (o.catalog && Array.isArray(o.catalog.fans) ? o.catalog.fans : []).filter((f) => f && f.id && f.brand && (f.model || f.generic));
    const brands = [...new Set(fans.map((f) => f.brand))].sort((a, b) => a.localeCompare(b));
    const OTHER = '\u0000other';
    const root = el('div', 'fan-pick');
    const form = el('div', 'fan-pick-form');
    const field = (label, input) => {
      const l = el('label', 'fan-pick-field');
      l.append(el('span', 'fan-pick-label', label), input);
      form.appendChild(l);
      return l;
    };
    const opt = (value, label, sel) => { const n = el('option', null, label); n.value = value; if (sel) n.selected = true; return n; };
    const brandSel = el('select'), modelSel = el('select'), sizeSel = el('select'), bladeSel = el('select');
    const fBrand = field(tx.brand, brandSel), fModel = field(tx.model, modelSel);
    const fSize = field(tx.size, sizeSel), fBlades = field(tx.blades, bladeSel);
    for (const n of SIZES) sizeSel.appendChild(opt(n, tx.mm(n)));
    for (let n = 5; n <= 11; n++) bladeSel.appendChild(opt(n, String(n)));
    const facts = el('p', 'fan-pick-facts');
    const look = el('div', 'fan-pick-look');
    // o.preview === false: the caller shows the fan itself (its own colours and blades on top of the model's) — the facts only
    const wh = wheel({ mm: 120, blades: 7, rpm: 0, px: 120, air: false });
    if (o.preview === false) look.append(facts); else look.append(wh.el, facts);
    root.append(form, look);
    void fBrand;

    let cur = null;
    let colour = pick(o.colour, COLOURS, 'auto');      // the user's colour for this fan: the preview shows what the pictures will
    function chosen() {
      if (brandSel.value === OTHER) {
        return { id: null, brand: null, model: null, mm: +sizeSel.value, blades: +bladeSel.value, generic: false, look: null };
      }
      const f = fans.find((x) => x.id === modelSel.value);
      return f ? { id: f.id, brand: f.brand, model: f.model || null, mm: f.mm, blades: f.blades, generic: f.generic === true, look: f.look || null } : null;
    }
    function models() {
      const b = brandSel.value;
      modelSel.replaceChildren(opt('', tx.choose));
      for (const f of fans.filter((x) => x.brand === b).sort((p, q) => p.mm - q.mm || !!p.generic - !!q.generic || (p.model || '').localeCompare(q.model || ''))) {
        modelSel.appendChild(opt(f.id, tx.option(f), cur && cur.id === f.id));
      }
    }
    function look2() {
      const other = brandSel.value === OTHER;
      fModel.hidden = other || !brandSel.value;
      fSize.hidden = !other;
      fBlades.hidden = !other || o.preview === false;   // the caller has its own control for the blades' number
      cur = chosen();
      facts.textContent = cur ? tx.facts(cur) : '';
      wh.update(cur ? { mm: cur.mm || 120, blades: cur.blades || null, min: null, max: null, rpm: 1200, state: 'run', look: cur.look, colour }
        : { mm: 120, blades: 7, rpm: 0, state: 'unknown', look: null, colour });
    }
    const changed = () => { look2(); if (typeof o.onChange === 'function') o.onChange(cur); };
    brandSel.addEventListener('change', () => { models(); changed(); });
    modelSel.addEventListener('change', changed);
    sizeSel.addEventListener('change', changed);
    bladeSel.addEventListener('change', changed);

    function set(value) {
      const v = value || {};
      const f = v.id ? fans.find((x) => x.id === v.id) : null;
      brandSel.replaceChildren(opt('', tx.choose));
      for (const b of brands) brandSel.appendChild(opt(b, b, f && f.brand === b));
      brandSel.appendChild(opt(OTHER, tx.other, !f && (v.mm || v.blades)));
      cur = f ? { id: f.id } : null;
      models();
      if (!f && (v.mm || v.blades)) {
        sizeSel.value = String(SIZES.includes(v.mm) ? v.mm : 120);
        bladeSel.value = String(clamp(num(v.blades, 7), 5, 11));
      } else {
        sizeSel.value = '120';
        bladeSel.value = '7';
      }
      look2();
    }
    set(o.value);
    return { el: root, set, value: () => cur, colour(c) { colour = pick(c, COLOURS, 'auto'); look2(); }, destroy() { wh.destroy(); } };
  }

  window.FanArt = { wheel, server, curve, picker, catalog, turns, styles, lookOf, gap, setGap, COLOURS, STATES, PLACES, KINDS, FLOWS, SIDES, LOOK_COLOURS, STYLES, SHAPES, STYLE_BLADES, HUB_KINDS,
    openOf, tipOf, masonry };        // the opening's and the blades' tips' radius (the suite pins the air between them)
})();
