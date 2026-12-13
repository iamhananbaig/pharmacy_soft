// Injected into every page while recording: a visible pointer, a ripple on each click, a ring
// around the control in use, a caption bar and a title chip. Driven by window.__guide.* calls
// from record.mjs. Plain DOM, no app code involved.
(() => {
  if (window.__guide) return;
  const css = `
    #g-cursor { position: fixed; z-index: 2147483647; width: 26px; height: 26px; pointer-events: none; left: -40px; top: -40px;
      transition: transform .08s ease-out; filter: drop-shadow(0 2px 3px rgba(0,0,0,.35)); }
    .g-ripple { position: fixed; z-index: 2147483646; width: 44px; height: 44px; margin: -22px 0 0 -22px; border-radius: 50%;
      border: 3px solid #f59e0b; background: rgba(245,158,11,.18); pointer-events: none; animation: g-rip .6s ease-out forwards; }
    @keyframes g-rip { from { transform: scale(.3); opacity: 1 } to { transform: scale(1.4); opacity: 0 } }
    #g-ring { position: fixed; z-index: 2147483645; border: 3px solid #f59e0b; border-radius: 10px; pointer-events: none;
      box-shadow: 0 0 0 4px rgba(245,158,11,.25); transition: all .25s ease; opacity: 0; }
    #g-caption { position: fixed; z-index: 2147483647; left: 50%; bottom: 22px; transform: translateX(-50%); max-width: 82%;
      background: rgba(17,24,39,.92); color: #fff; font: 600 21px/1.35 system-ui, sans-serif; padding: 12px 22px; border-radius: 14px;
      text-align: center; box-shadow: 0 6px 24px rgba(0,0,0,.3); pointer-events: none; opacity: 0; transition: opacity .25s; }
    #g-title { position: fixed; z-index: 2147483647; left: 50%; transform: translateX(-50%); top: 8px; background: #047857; color: #fff;
      font: 600 15px/1 system-ui, sans-serif; padding: 9px 14px; border-radius: 999px; pointer-events: none; opacity: 0; transition: opacity .25s; }
  `;
  const mount = () => {
    if (document.getElementById('g-cursor')) return;
    const style = document.createElement('style');
    style.textContent = css;
    document.head.appendChild(style);
    const cursor = document.createElement('div');
    cursor.id = 'g-cursor';
    cursor.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26"><path d="M4 2l15 11-6.5 1.2 3.8 7.3-2.9 1.5-3.8-7.4L4 20z" fill="#111" stroke="#fff" stroke-width="1.5"/></svg>';
    const ring = document.createElement('div'); ring.id = 'g-ring';
    const caption = document.createElement('div'); caption.id = 'g-caption';
    const title = document.createElement('div'); title.id = 'g-title';
    document.body.append(cursor, ring, caption, title);
    const s = window.__guideState;
    if (s) { window.__guide.caption(s.caption); window.__guide.title(s.title); window.__guide.move(s.x, s.y); }
  };
  window.__guideState = window.__guideState || { caption: '', title: '', x: -40, y: -40 };
  window.__guide = {
    move(x, y) {
      window.__guideState.x = x; window.__guideState.y = y;
      const c = document.getElementById('g-cursor');
      if (c) { c.style.left = `${x - 4}px`; c.style.top = `${y - 2}px`; }
    },
    click(x, y) {
      const r = document.createElement('div');
      r.className = 'g-ripple'; r.style.left = `${x}px`; r.style.top = `${y}px`;
      document.body.appendChild(r);
      setTimeout(() => r.remove(), 700);
    },
    ring(box) {
      const el = document.getElementById('g-ring');
      if (!el) return;
      if (!box) { el.style.opacity = '0'; return; }
      Object.assign(el.style, { left: `${box.x - 6}px`, top: `${box.y - 6}px`, width: `${box.width + 12}px`, height: `${box.height + 12}px`, opacity: '1' });
    },
    caption(text) {
      window.__guideState.caption = text;
      const el = document.getElementById('g-caption');
      if (!el) return;
      el.textContent = text || '';
      el.style.opacity = text ? '1' : '0';
    },
    title(text) {
      window.__guideState.title = text;
      const el = document.getElementById('g-title');
      if (!el) return;
      el.textContent = text || '';
      el.style.opacity = text ? '1' : '0';
    },
  };
  document.addEventListener('mousemove', (e) => window.__guide.move(e.clientX, e.clientY), true);
  document.addEventListener('mousedown', (e) => window.__guide.click(e.clientX, e.clientY), true);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount); else mount();
  new MutationObserver(() => { if (!document.getElementById('g-cursor') && document.body) mount(); }).observe(document.documentElement, { childList: true, subtree: false });
})();
