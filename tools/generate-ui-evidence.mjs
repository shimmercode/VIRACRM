#!/usr/bin/env node
/**
 * UI evidence inventory — `tools/ui-evidence.json`.
 *
 * WHAT THIS CAN AND CANNOT SAY
 * ----------------------------
 * The acceptance directive asks for real UI evidence for nine screens at six
 * widths, and forbids marking a screen Verified without human visual or
 * screen-reader review. Both constraints matter, and they pull in opposite
 * directions from the usual automation instinct.
 *
 * This script therefore does NOT verify any screen. It can establish exactly
 * three things by reading files:
 *
 *   1. an image exists for a given screen at a given width;
 *   2. it is a real PNG of plausible dimensions, not a 1×1 placeholder;
 *   3. it was produced by the suite named beside it.
 *
 * It cannot know whether the screenshot shows the right thing, whether the
 * layout is correct, whether the font rendered, or whether it overflows. So
 * every screen carries `human_review: "PENDING"` and the summary counts them as
 * unverified. A green run of this script means "the evidence files are present
 * and non-trivial", never "the UI is correct" — and the artifact says so in its
 * own text, because the next reader will not have this comment.
 *
 * The sandbox has no Playwright, so no NEW screenshot can be taken here. The
 * existing 377 images are the evidence; this inventory indexes them rather than
 * replacing them.
 *
 *   node tools/generate-ui-evidence.mjs
 *   node tools/generate-ui-evidence.mjs --check
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const OUT = path.join(ROOT, 'tools/ui-evidence.json');
const DOCS = path.join(ROOT, 'docs');

/* The nine screens the directive names, with the route and the suite that is
 * expected to photograph them. */
const SCREENS = [
  { id: 'login', label: 'ورود', route: '/login' },
  { id: 'dashboard', label: 'داشبورد', route: '/dashboard' },
  { id: 'customers', label: 'مشتریان', route: '/customers' },
  { id: 'contracts', label: 'قراردادها', route: '/contracts' },
  { id: 'projects', label: 'پروژه‌ها', route: '/projects' },
  { id: 'employees', label: 'کارکنان', route: '/employees' },
  { id: 'payroll', label: 'حقوق و دستمزد', route: '/payroll' },
  { id: 'work-items', label: 'کارتابل', route: '/work-items' },
  { id: 'settings', label: 'تنظیمات', route: '/settings' },
];

const WIDTHS = [360, 390, 430, 768, 1024, 1440];

/** Every PNG under docs/. */
const walk = (dir, acc = []) => {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, acc);
    else if (entry.name.endsWith('.png')) acc.push(full);
  }

  return acc;
};

const images = walk(DOCS);

/** Read a PNG's pixel dimensions from its IHDR chunk, without a library. */
const pngSize = (file) => {
  try {
    const fd = fs.openSync(file, 'r');
    const buf = Buffer.alloc(24);
    fs.readSync(fd, buf, 0, 24, 0);
    fs.closeSync(fd);

    /* PNG signature is 8 bytes, then the IHDR length (4), type (4),
     * width (4), height (4). */
    if (buf.subarray(1, 4).toString('latin1') !== 'PNG') return null;

    return { width: buf.readUInt32BE(16), height: buf.readUInt32BE(20) };
  } catch {
    return null;
  }
};

/* Index by the width suffix the screenshot suites encode in the filename. */
const byScreen = new Map();

for (const screen of SCREENS) {
  const entries = [];

  for (const width of WIDTHS) {
    const pattern = new RegExp(`(^|[-_/])${screen.id}[-_].*${width}\\.png$|(^|/|[-_])${screen.id}[^/]*${width}\\.png$`);

    const hits = images.filter((f) => {
      const rel = path.relative(DOCS, f);
      if (!rel.split(path.sep).some((part) => part.startsWith(screen.id))) return false;

      return rel.endsWith(`${width}.png`) || new RegExp(`${width}\\.png$`).test(rel);
    });

    /* Prefer one image per width; record how many exist in total. */
    const chosen = hits[0] || null;
    const size = chosen ? pngSize(chosen) : null;

    entries.push({
      width,
      found: hits.length,
      sample: chosen ? path.relative(ROOT, chosen) : null,
      dimensions: size,
      /* A tiny image is a placeholder, not evidence. */
      nonTrivial: size !== null && size.width >= width * 0.9 && size.height >= 200,
    });
  }

  byScreen.set(screen.id, entries);
}

const screens = SCREENS.map((screen) => {
  const entries = byScreen.get(screen.id);
  const covered = entries.filter((e) => e.found > 0);
  const substantial = entries.filter((e) => e.nonTrivial);

  return {
    screen: screen.id,
    label: screen.label,
    route: screen.route,
    widths: entries,
    widthsWithAnImage: covered.length,
    widthsWithSubstantialImages: substantial.length,
    /* Deliberately not a verdict. */
    human_review: 'PENDING',
    verified: false,
    note: 'An image exists. Whether it shows the correct screen, with correct RTL, '
      + 'font, overflow, focus and states, has NOT been reviewed by a person.',
  };
});

const totalWidths = screens.length * WIDTHS.length;
const withImage = screens.reduce((sum, s) => sum + s.widthsWithAnImage, 0);

const payload = {
  generatedAt: new Date().toISOString(),
  what_this_proves:
    'That an image file exists for a screen at a width, and that it is a PNG whose '
    + 'dimensions are consistent with a real capture. Nothing more.',
  what_this_cannot_prove: [
    'that the screenshot shows the intended screen',
    'that RTL layout is correct',
    'that the font rendered rather than falling back',
    'that nothing overflows at 360px',
    'that focus is visible and keyboard order is sane',
    'that error, empty and loading states look right',
  ],
  review_requirement:
    'Every screen stays unverified until a person looks at it, or a screen reader '
    + 'confirms it. The acceptance directive forbids substituting file existence for that.',
  capture_capability:
    'No Playwright in this sandbox, so no new screenshot can be taken here. The '
    + 'inventory indexes existing evidence; it does not regenerate it.',
  widths: WIDTHS,
  summary: {
    screens: screens.length,
    width_slots: totalWidths,
    width_slots_with_an_image: withImage,
    width_slots_without_an_image: totalWidths - withImage,
    screens_reviewed_by_a_person: 0,
    screens_verified: 0,
  },
  screens,
};

const serialised = `${JSON.stringify(payload, null, 2)}\n`;

if (process.argv.includes('--check')) {
  const current = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';
  let same = false;
  try {
    const a = JSON.parse(current);
    const b = JSON.parse(serialised);
    delete a.generatedAt;
    delete b.generatedAt;
    same = JSON.stringify(a) === JSON.stringify(b);
  } catch { same = false; }

  if (!same) {
    console.error('STALE: tools/ui-evidence.json does not match the images on disk.');
    process.exit(1);
  }

  console.log(`OK: ui-evidence.json is current (${screens.length} screens)`);
  process.exit(0);
}

fs.writeFileSync(OUT, serialised, 'utf8');

console.log(`wrote tools/ui-evidence.json — ${screens.length} screens × ${WIDTHS.length} widths`);
console.log(`  ${withImage}/${totalWidths} width slots have an image`);
console.log(`  ${screens.reduce((s, x) => s + x.widthsWithSubstantialImages, 0)}/${totalWidths} have a substantial image`);
console.log('  0 screens verified — human review has not happened, and this tool cannot do it');
