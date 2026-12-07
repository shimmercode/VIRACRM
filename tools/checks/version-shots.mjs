#!/usr/bin/env node
/**
 * VIRA CRM — the application reports its own version, seen in a real browser.
 *
 * REQ-15.04 asks for «شماره نسخه». Before this round the application had no
 * version at all: CHANGELOG was narrative, migrations were dated, and nothing
 * anywhere said which build was running. An operator on a support call could
 * not answer "which version are you on?" without shell access.
 *
 * The version is now read from a VERSION file, carried through
 * config('app.version'), and printed in the footer of every authenticated page.
 * cutover-runbook asserts the three links in that chain from the files; this
 * suite proves the last link the way the order requires — by rendering the
 * page in a browser, at the widths the client will actually use, and reading
 * the text off the screen.
 *
 * If the footer silently stops rendering (a layout refactor, a config key
 * renamed) the files still look right and only the browser can tell.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Checks } from './lib/flow-harness.mjs';
import { startBrowserFlow, uiLogin } from './lib/browser-flow.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const OUT = path.join(ROOT, 'docs/evidence/version');
const c = new Checks('version visibility');
const check = (id, ok, detail) => c.check(id, ok, detail);

const expected = fs.readFileSync(path.join(ROOT, 'VERSION'), 'utf8').trim();

/*
 * Clearing the evidence directory is destructive, and it used to happen before
 * anything that could fail. If the browser or the seeded database is missing,
 * the new screenshots are never taken and the old ones are already gone — the
 * repository loses twelve images and the run reports BLOCKED, so nothing draws
 * attention to the loss.
 *
 * So the old files are moved aside rather than deleted, and only discarded once
 * a fresh capture has succeeded. A run that cannot start puts everything back.
 */
/*
 * The stash directory must NOT collide with a tracked evidence directory.
 *
 * `OUT + '.previous'` is `docs/evidence/version.previous` — which is a real,
 * committed evidence directory in this repository. The first line of the
 * restore logic was `rmSync(STASH)`, so every run of this suite DELETED the
 * committed evidence before doing anything else. When the suite then could not
 * start a browser (no Chromium here), it renamed nothing back, and thirteen
 * tracked PNGs were gone from the working tree.
 *
 * A run that proves nothing must not destroy what an earlier run proved. The
 * stash now lives outside the evidence tree, under .arena/, which is untracked.
 */
const STASH = path.join(ROOT, '.arena', 'stash', 'version-shots');
const hadPrevious = fs.existsSync(OUT);
if (hadPrevious) {
  fs.mkdirSync(path.dirname(STASH), { recursive: true });
  fs.rmSync(STASH, { recursive: true, force: true });
  fs.renameSync(OUT, STASH);
}

let flow;
try {
  flow = await startBrowserFlow('version-shots');
} catch (err) {
  if (hadPrevious) {
    fs.rmSync(OUT, { recursive: true, force: true });
    fs.renameSync(STASH, OUT);
  }
  console.log(`BLOCKED  T-VER-startup  ${String(err.message).split('\n')[0]}`);
  console.log('');
  console.log(`  ${hadPrevious ? 'The previous screenshots were restored unchanged.' : 'There were no previous screenshots to preserve.'}`);
  console.log('  Nothing was captured, so nothing is claimed.');
  console.log('');
  console.log('--- summary ---');
  console.log('0/1 passed, 1 blocked');
  process.exit(2);
}

fs.mkdirSync(OUT, { recursive: true });

try {
  const page = await flow.context.newPage();
  await uiLogin(page, flow.baseUrl, 'admin', flow.password);

  check('T-VER-LOGIN', !page.url().includes('/login'), `logged in, landed on ${page.url().replace(flow.baseUrl, '')}`);

  // The footer is on the dashboard, which is the page every signed-in user
  // sees first — if it is anywhere, it is here.
  await page.goto(`${flow.baseUrl}/`, { waitUntil: 'domcontentloaded' });

  const footer = page.locator('.v-version');
  const count = await footer.count();
  const text = count ? (await footer.first().innerText()).trim() : '';

  check('T-VER-RENDERED', count === 1 && text.includes(expected),
    count === 1
      ? `footer reads «${text}» and VERSION is ${expected}`
      : `no .v-version element on the dashboard (count ${count})`);

  // Visible, not merely present: a footer with display:none is not a version
  // an operator can read.
  const box = count ? await footer.first().boundingBox() : null;
  check('T-VER-VISIBLE', Boolean(box) && box.height > 0 && box.width > 0,
    box ? `${Math.round(box.width)}x${Math.round(box.height)} px at ${Math.round(box.x)},${Math.round(box.y)}` : 'no bounding box');

  // Screenshots at the widths the client named, so the footer is proven at the
  // size a real user has — including the narrowest, where a layout is most
  // likely to drop something to fit.
  for (const width of [360, 390, 430, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: width < 700 ? 880 : 900 });
    await page.goto(`${flow.baseUrl}/`, { waitUntil: 'domcontentloaded' });

    const narrow = page.locator('.v-version');
    const visible = await narrow.count() === 1 && (await narrow.first().innerText()).includes(expected);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);

    check(`T-VER-${width}`, visible && !overflow,
      visible
        ? `${width}px: version present${overflow ? ', BUT the page overflows horizontally' : ', no horizontal overflow'}`
        : `${width}px: version missing`);

    /*
     * The footer sits below the fold on a long dashboard, so a plain viewport
     * screenshot would be evidence of the PAGE, not of the version — the first
     * draft of this suite did exactly that and proved nothing. Scroll the
     * footer into view first so the image actually shows the claim, then take
     * one viewport shot and one full-page shot.
     */
    await narrow.first().scrollIntoViewIfNeeded();
    await page.waitForTimeout(150);

    // Prove it is inside the viewport NOW, so the screenshot below cannot be
    // another picture of an empty page bottom.
    const inView = await page.evaluate(() => {
      const el = document.querySelector('.v-version');
      if (! el) return false;
      const r = el.getBoundingClientRect();
      return r.top >= 0 && r.bottom <= window.innerHeight + 1;
    });

    if (! inView) {
      check(`T-VER-${width}`, false, `${width}px: version could not be scrolled into view`);
      continue;
    }
    await page.screenshot({ path: path.join(OUT, `dashboard-version-${width}.png`), fullPage: false });
    await page.screenshot({ path: path.join(OUT, `dashboard-full-${width}.png`), fullPage: true });
  }

  await page.close();
} finally {
  await flow.close();
}

// The screenshots must actually exist; a suite that claims to have looked at
// something it never wrote is the failure mode this guards.
const shots = fs.readdirSync(OUT).filter((f) => f.endsWith('.png'));
check('T-VER-EVIDENCE', shots.length === 12,
  `${shots.length} screenshots written (6 viewport + 6 full-page)`);

process.exit(c.summary() ? 0 : 1);
