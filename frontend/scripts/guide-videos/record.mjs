// Records the guide videos from the real app: a browser drives it like a person would, with a
// visible pointer and captions (overlay.js), and ffmpeg turns each recording into a small MP4 in
// public/guide/videos/. Run it against a throwaway copy, never the live server — see README.md.
//
//   node scripts/guide-videos/record.mjs [--base http://127.0.0.1:5174] [--only sale,return] [--chrome /usr/bin/chromium]
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, rmSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer-core';
import { VIDEOS } from './videos/index.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const arg = (name, fallback) => { const i = process.argv.indexOf(`--${name}`); return i > 0 ? process.argv[i + 1] : fallback; };
const BASE = arg('base', 'http://127.0.0.1:5174');
const ONLY = arg('only', '')?.split(',').filter(Boolean);
const CHROME = arg('chrome', process.env.CHROME ?? '/usr/bin/chromium');
const OUT = resolve(here, '../../public/guide/videos');
const TMP = resolve(here, '.tmp');
const VIEW = { width: 1280, height: 800 };
const BRANCH = Number(arg('branch', '1'));
const overlay = readFileSync(join(here, 'overlay.js'), 'utf8');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const tokens = {};
const sessions = {};
/** The API as a user at the main branch (the access token from sign-in; the refresh cookie isn't needed). */
async function api(email, method, path, body) {
  const call = async (m, p, b, token) => {
    const res = await fetch(`${BASE}/api/v1${p}`, { method: m, body: b ? JSON.stringify(b) : undefined,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Branch-Id': String(BRANCH), ...(token && { Authorization: `Bearer ${token}` }) } });
    const json = await res.json().catch(() => null);
    if (!res.ok) throw new Error(`${m} ${p}: ${res.status} ${JSON.stringify(json)}`);
    return json;
  };
  tokens[email] ??= (await call('POST', '/auth/login', { email, password: 'password', device_name: 'guide-videos' })).access_token;
  return call(method, path, body, tokens[email]);
}

/** What a video script uses: sign in, start recording, caption, point, click, type. */
class Guide {
  constructor(browser, id) { this.browser = browser; this.id = id; this.parts = []; this.x = VIEW.width / 2; this.y = VIEW.height / 2; }

  /** A tab in `email`'s own browser session (signed in once, then reused — sign-ins are rate-limited). */
  async open(email) {
    if (this.page) await this.page.close();
    const known = sessions[email];
    sessions[email] ??= await this.browser.createBrowserContext();
    this.page = await sessions[email].newPage();
    await this.page.setViewport(VIEW);
    await this.page.evaluateOnNewDocument(overlay);
    this.page.on('dialog', (d) => d.dismiss().catch(() => {}));
    return { page: this.page, known };
  }

  /** Signs in (off camera; once per person) and opens `path`. */
  async signIn(email, path = '/', password = 'password') {
    const { page, known } = await this.open(email);
    if (!known) {
      for (let attempt = 0; ; attempt++) {
        await page.goto(`${BASE}/login`, { waitUntil: 'networkidle0' });
        await page.type('input[type=email]', email);
        await page.type('input[type=password]', password);
        await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }).catch(() => {}), page.keyboard.press('Enter')]);
        await sleep(800);
        if (!page.url().includes('/login')) break;
        if (attempt === 3) throw new Error(`${this.id}: could not sign in as ${email}`);
        await sleep(30000); // too many sign-ins: wait for the limit to pass
      }
    }
    await page.goto(`${BASE}${path}`, { waitUntil: 'networkidle0' });
    await sleep(1200);
    if (page.url().includes('/login')) throw new Error(`${this.id}: ${email} was signed out`);
    await this.page.evaluate((x, y) => window.__guide?.move(x, y), this.x, this.y);
  }

  /** Hides the menu (more room for wide screens such as the till). */
  async hideMenu() {
    await this.page.evaluate(() => document.querySelector('[data-sidebar="trigger"]')?.click());
    await sleep(500);
  }

  /** Sells through the API as `email` (off camera): `[[product name, pack name, qty]]`, payments optional. */
  async sell(email, lines, payments) {
    const items = [];
    for (const [name, pack, quantity] of lines) {
      const r = (await api(email, 'GET', `/pos/search?q=${encodeURIComponent(name)}`)).items[0];
      const unit = r.units.find((u) => u.name === pack);
      items.push({ product_unit_id: unit.id, quantity });
    }
    return api(email, 'POST', '/sales', { client_ref: crypto.randomUUID(), items, ...(payments && { payments }) });
  }

  async record(title) {
    mkdirSync(TMP, { recursive: true });
    const file = join(TMP, `${this.id}-${this.parts.length}.webm`);
    await this.page.evaluate((t) => window.__guide?.title(t), title ?? '');
    this.recorder = await this.page.screencast({ path: file });
    this.parts.push(file);
    await sleep(600);
  }

  async stop() { await sleep(900); await this.recorder?.stop(); this.recorder = null; }

  /** Shows a caption long enough to read it. */
  async caption(text, hold) {
    await this.page.evaluate((t) => window.__guide?.caption(t), text);
    await sleep(hold ?? Math.max(2000, text.length * 52));
  }

  async title(text) { await this.page.evaluate((t) => window.__guide?.title(t), text); }

  /** A target: CSS selector, or { text, tag?, nth?, exact? } — the visible element showing that text. */
  async find(target, { timeout = 8000 } = {}) {
    const t = typeof target === 'string' ? { css: target } : target;
    const end = Date.now() + timeout;
    while (Date.now() < end) {
      const handle = await this.page.evaluateHandle((t) => {
        const visible = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
        let list;
        if (t.css) list = [...document.querySelectorAll(t.css)];
        else {
          const tags = t.tag ?? 'button, a, [role=tab], [role=option], [role=menuitem], label, li, td, th, h1, h2, h3, h4, p, span, div';
          const norm = (s) => s.replace(/\s+/g, ' ').trim();
          list = [...document.querySelectorAll(tags)].filter((el) => {
            const txt = norm(el.innerText ?? '');
            return t.exact === false ? txt.includes(t.text) : (txt === t.text || txt.startsWith(t.text));
          });
          // The innermost match: drop elements that contain another match.
          list = list.filter((el) => !list.some((o) => o !== el && el.contains(o)));
        }
        list = list.filter((el) => !el.closest('#g-caption, #g-title') && visible(el));
        return list[t.nth ?? 0] ?? null;
      }, t);
      const el = handle.asElement();
      if (el) return el;
      await sleep(200);
    }
    throw new Error(`${this.id}: not found ${JSON.stringify(target)}`);
  }

  async box(target) {
    const el = await this.find(target);
    await el.evaluate((e) => e.scrollIntoView({ block: 'center', behavior: 'instant' })).catch(() => {});
    await sleep(150);
    return { el, box: await el.boundingBox() };
  }

  /** Glides the pointer to the target, like a hand on a mouse. */
  async point(target, { ring = true } = {}) {
    const { el, box } = await this.box(target);
    const tx = box.x + box.width / 2, ty = box.y + box.height / 2;
    const steps = Math.max(12, Math.min(40, Math.hypot(tx - this.x, ty - this.y) / 18));
    for (let i = 1; i <= steps; i++) {
      const k = i / steps, e = k < 0.5 ? 2 * k * k : 1 - (-2 * k + 2) ** 2 / 2;
      await this.page.mouse.move(this.x + (tx - this.x) * e, this.y + (ty - this.y) * e);
      await sleep(14);
    }
    this.x = tx; this.y = ty;
    if (ring) await this.page.evaluate((b) => window.__guide?.ring(b), box);
    await sleep(250);
    return el;
  }

  async unring() { await this.page.evaluate(() => window.__guide?.ring(null)); }

  async click(target, opts = {}) {
    await this.point(target, opts);
    await this.page.mouse.click(this.x, this.y);
    await sleep(opts.after ?? 700);
    await this.unring();
  }

  /** Clicks into a field and types, a key at a time. */
  async type(target, text, { clear = true, delay = 80, after = 500 } = {}) {
    const el = await this.point(target);
    await this.page.mouse.click(this.x, this.y);
    if (clear) await el.evaluate((e) => { if ('value' in e) e.select?.(); });
    await this.page.keyboard.type(String(text), { delay });
    await sleep(after);
    await this.unring();
  }

  async press(key, after = 700) { await this.page.keyboard.press(key); await sleep(after); }

  /** A drop-down (native select): ringed, then the option chosen by its text. */
  async choose(target, optionText) {
    const el = await this.point(target);
    await sleep(400);
    await el.evaluate((s, txt) => {
      const o = [...s.options].find((x) => x.text.includes(txt));
      if (!o) throw new Error(`no option ${txt}`);
      const set = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set;
      set.call(s, o.value);
      s.dispatchEvent(new Event('change', { bubbles: true }));
    }, optionText);
    await sleep(800);
    await this.unring();
  }

  async wait(ms) { await sleep(ms); }

  async waitFor(target, timeout = 10000) { return this.find(target, { timeout }); }

  /** Calls the API as a user, off camera (to set up data): `api('cashier@pharmacy.local', 'POST', '/sales', {...})`. */
  async api(email, method, path, body) { return api(email, method, path, body); }
}

/** Joins the parts of one video and encodes a small MP4 (H.264, web-ready). */
function encode(parts, out) {
  const list = join(TMP, 'list.txt');
  writeFileSync(list, parts.map((p) => `file '${p}'`).join('\n'));
  execFileSync('ffmpeg', ['-y', '-loglevel', 'error', '-f', 'concat', '-safe', '0', '-i', list,
    '-vf', 'fps=25,scale=1280:-2', '-c:v', 'libx264', '-preset', 'slow', '-crf', '30', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-an', out]);
}

const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox', '--hide-scrollbars', `--window-size=${VIEW.width},${VIEW.height}`] });
mkdirSync(OUT, { recursive: true });
try {
  for (const v of VIDEOS.filter((x) => !ONLY.length || ONLY.includes(x.id))) {
    const g = new Guide(browser, v.id);
    process.stdout.write(`Recording ${v.id}… `);
    try {
      await v.run(g);
    } catch (err) {
      const shot = join(here, `failed-${v.id}.png`);
      await g.page?.screenshot({ path: shot }).catch(() => {});
      console.log(`failed — screen saved to ${shot}`);
      throw err;
    }
    if (g.recorder) await g.stop();
    const out = join(OUT, `${v.id}.mp4`);
    encode(g.parts, out);
    console.log(`→ ${out}`);
    g.parts.forEach((p) => existsSync(p) && rmSync(p));
    await g.page?.close();
  }
} finally {
  await browser.close();
  rmSync(TMP, { recursive: true, force: true });
}
