# Guide videos

Short videos of the everyday jobs for the in-app User guide (`public/guide/videos/*.mp4`, shown
by `src/lib/guide.ts` → `clip()` and `GUIDE_VIDEOS`). They are recorded from the real app: a
headless Chromium drives it like a person — a visible pointer, a ring around the control in use and
a caption for each step (`overlay.js`) — and ffmpeg encodes each one (H.264, ~0.5 MB a minute).

Record them again whenever one of their screens changes. Each video is a script in `videos/`.

## Recording

Never against the live server or the dev database — use the throwaway copy on `pharmacy_test`:

```bash
# 1. Fresh demo data (branches, staff, catalogue) + stock and the cashier at the main branch
cd api
DB_DATABASE=pharmacy_test php artisan migrate:fresh --seed --force
DB_DATABASE=pharmacy_test php artisan db:seed --class=GuideVideoSeeder --force

# 2. The API on that database (not `artisan serve`: it ignores DB_DATABASE)
cd public && DB_DATABASE=pharmacy_test php -S 127.0.0.1:8001 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php

# 3. The web app pointing at it (a copy of vite.config.ts with the proxy on :8001)
cd frontend && sed 's#localhost:8000#127.0.0.1:8001#' vite.config.ts > vite.review.config.ts
npx vite --config vite.review.config.ts --host 127.0.0.1 --port 5174

# 4. Record (all, or some): needs chromium and ffmpeg
node scripts/guide-videos/record.mjs [--only sale,return] [--chrome /usr/bin/chromium]
```

Record all of them in one run from fresh data: later videos use the bills the earlier ones made
(the return, the shift closing and the day end). Delete `vite.review.config.ts` afterwards.

If a step fails, the screen at that moment is saved as `failed-<video>.png` here.

## Writing a video

```js
export default {
  id: 'sale', title: 'Making a sale',
  async run(g) {
    await g.signIn('cashier@pharmacy.local', '/pos'); // off camera; once per person
    await g.record('Making a sale');                   // recording starts; the title chip
    await g.caption('Scan the barcode — or type the name.');
    await g.type('input[placeholder^="Scan"]', 'panadol');
    await g.click({ text: 'Strip', tag: 'ul button' });
  },
};
```

Targets are a CSS selector or `{ text, tag?, nth?, exact? }` (the visible element showing that
text). `g.choose(select, optionText)` for drop-downs, `g.point()` to show without clicking,
`g.stop()` + `g.signIn(other)` + `g.record()` to switch person mid-video, `g.sell(email, lines,
payments)` / `g.api(email, method, path, body)` to set up data off camera. Add the video to
`videos/index.mjs`, then to `GUIDE_VIDEOS` and a topic in `src/lib/guide.ts`.
