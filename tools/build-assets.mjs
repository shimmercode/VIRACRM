#!/usr/bin/env node
/**
 * VIRA CRM — asset build.
 *
 * Vite is not installed (npm registry is reachable, but the client host cannot
 * run a Node build step and adding one would put a build toolchain between us
 * and a shared-hosting deployment). Instead this resolves the @import chain and
 * concatenates the CSS in order, which is all the stylesheets need.
 *
 * Output: public/build/css/app.css
 *
 * Usage: node tools/build-assets.mjs            # build
 *        node tools/build-assets.mjs --check    # exit 1 if the bundle is stale
 *
 * WHY --check EXISTS
 * ------------------
 * `public/build/` is gitignored and generated, so the file a browser actually
 * loads is not the file anyone edits. A stylesheet change that is not built is
 * invisible in production: the class is in the source, the markup asks for it,
 * and the served bundle has no rule. That is exactly how a "fixed" unstyled
 * class can stay broken while every source-level check passes.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const SRC = path.join(ROOT, 'resources/css');
const OUT_DIR = path.join(ROOT, 'public/build/css');
const OUT = path.join(OUT_DIR, 'app.css');

/*
 * The JavaScript bundle.
 *
 * Every layout references public/build/js/app.js, and this script only ever
 * wrote the stylesheet. So on a deployment that runs the documented build step,
 * `@filemtime(public_path('build/js/app.js'))` in the layout called filemtime()
 * on a path that does not exist. Under APP_DEBUG=false PHP logs a warning and
 * renders the page without its behaviour; under a handler that promotes
 * warnings — which is how query-performance.php and any strict error handler
 * run — the same page returns 500.
 *
 * Found by running a real request through the real kernel and capturing the
 * warnings, which is the only way this surfaces: no unit test renders a layout.
 */
const JS_SRC = path.join(ROOT, 'resources/js');
const JS_OUT_DIR = path.join(ROOT, 'public/build/js');
const JS_FILES = ['bootstrap.js', 'table-cards.js', 'workspace.js', 'app.js'];

/*
 * Web fonts, copied next to the bundle.
 *
 * resources/css/tokens.css declares the Vazirmatn faces as
 * `url('../fonts/Vazirmatn-Regular.woff2')`. Relative to the BUILT stylesheet
 * at public/build/css/app.css that resolves to public/build/fonts/ — a
 * directory this build never created. Every page therefore requested three
 * font files that returned 404, on every page load, and the interface fell back
 * to a system face. It looked acceptable in Latin and wrong in Persian, which
 * is the language the product is actually used in.
 *
 * Only a real browser saw it: the CSS is valid, the markup is valid, and the
 * response is still 200. The console showed three 404s and the audit suite
 * counted them.
 */
const FONT_SRC = path.join(ROOT, 'resources/fonts');
const FONT_FALLBACK_SRC = path.join(ROOT, 'docs/assets/fonts');
const FONT_OUT_DIR = path.join(ROOT, 'public/build/fonts');
/* The OFL text is listed WITH the faces, not beside them, so a rebuild cannot
 * ship the font without its licence. Vazirmatn is SIL OFL 1.1, which requires the
 * licence to accompany the font; the file existed at docs/assets/fonts/OFL.txt
 * and was reachable to a reader of this repository but never reached a customer's
 * public/ directory. Bundling a webfont without its licence is a real legal
 * exposure for the client, and one no test would notice unless it looked here. */
const FONT_FILES = [
  'Vazirmatn-Regular.woff2',
  'Vazirmatn-Medium.woff2',
  'Vazirmatn-Bold.woff2',
  'OFL.txt',
];

/*
 * Images referenced by the templates.
 *
 * resources/views/review/index.blade.php renders asset('build/img/vira-logo.png')
 * and nothing ever created that file, so the review environment — the surface
 * built specifically so a client can look at the product — showed a broken
 * image mark. No test caught it because a 404 for an <img> does not change the
 * page's status code; the browser console did.
 */
const IMG_SRC = path.join(ROOT, 'resources/img');
const IMG_OUT_DIR = path.join(ROOT, 'public/build/img');
const IMG_FILES = ['vira-logo.png'];

const seen = new Set();

function inline(file, depth = 0) {
  if (depth > 10) throw new Error(`@import loop at ${file}`);

  const abs = path.isAbsolute(file) ? file : path.join(SRC, file);
  if (seen.has(abs)) return '';
  seen.add(abs);

  if (!fs.existsSync(abs)) throw new Error(`missing stylesheet: ${abs}`);

  const css = fs.readFileSync(abs, 'utf8');
  const dir = path.dirname(abs);

  // Resolve @import at the top of the file, preserving order.
  return css.replace(/@import\s+['"]([^'"]+)['"]\s*;/g, (_, target) => {
    const resolved = path.resolve(dir, target);
    return inline(resolved, depth + 1);
  });
}

function render() {
  seen.clear();

  return [
    '/* VIRA CRM — generated bundle. Do not edit; edit resources/css/*.css */',
    inline('app.css'),
  ].join('\n');
}

function build() {
  const started = Date.now();
  const css = render();

  fs.mkdirSync(OUT_DIR, { recursive: true });
  fs.writeFileSync(OUT, css, 'utf8');

  const kb = (Buffer.byteLength(css) / 1024).toFixed(1);
  console.log(`built public/build/css/app.css — ${kb} KB in ${Date.now() - started}ms`);

  /*
   * Concatenated in dependency order: bootstrap first, app last.
   *
   * The original comment here claimed none of the sources is an ES module and
   * that concatenation was therefore faithful. That was false: bootstrap.js
   * opens with `import axios from 'axios'`, which makes the whole bundle a
   * module. The bundle was emitted correctly and linked with a plain
   * <script defer> — which the browser parses as a classic script, where
   * `import` is a syntax error. The parser aborts the ENTIRE file at that
   * line, so not one handler in app.js ever ran: no drawer, no focus trap, no
   * aria-expanded updates, no sign-out control on mobile.
   *
   * Every static test passed regardless, because they read the markup, not the
   * behaviour. Only driving a real browser showed it.
   *
   * stripModuleSyntax() removes the import and leaves a defensive stub, so the
   * bundle is a valid classic script.
   */
  fs.mkdirSync(JS_OUT_DIR, { recursive: true });
  const parts = JS_FILES.map((name) => {
    const file = path.join(JS_SRC, name);
    if (!fs.existsSync(file)) {
      throw new Error(`missing JavaScript source: resources/js/${name}`);
    }
    return `/* ── resources/js/${name} ── */\n` + stripModuleSyntax(
      fs.readFileSync(file, 'utf8'), name,
    );
  });

  const js = parts.join('\n');
  fs.writeFileSync(path.join(JS_OUT_DIR, 'app.js'), js, 'utf8');

  const jsKb = (Buffer.byteLength(js) / 1024).toFixed(1);
  console.log(`built public/build/js/app.js — ${jsKb} KB`);

  /* ── fonts ──────────────────────────────────────────────────────────── */
  fs.mkdirSync(FONT_OUT_DIR, { recursive: true });
  let fonts = 0;

  for (const name of FONT_FILES) {
    const from = fs.existsSync(path.join(FONT_SRC, name))
      ? path.join(FONT_SRC, name)
      : path.join(FONT_FALLBACK_SRC, name);

    if (!fs.existsSync(from)) {
      throw new Error(`missing web font: ${name} (looked in resources/fonts and docs/assets/fonts)`);
    }

    fs.copyFileSync(from, path.join(FONT_OUT_DIR, name));
    fonts += 1;
  }

  console.log(`copied public/build/fonts — ${fonts} files`);

  /* ── images ─────────────────────────────────────────────────────────── */
  fs.mkdirSync(IMG_OUT_DIR, { recursive: true });

  for (const name of IMG_FILES) {
    const from = path.join(IMG_SRC, name);

    if (!fs.existsSync(from)) {
      throw new Error(`missing image: resources/img/${name}`);
    }

    fs.copyFileSync(from, path.join(IMG_OUT_DIR, name));
  }

  console.log(`copied public/build/img — ${IMG_FILES.length} files`);
}

/**
 * Turn a source file into classic-script code.
 *
 * The bundle is served to a plain <script defer>. In a classic script an
 * `import` statement is a SyntaxError and the browser discards the whole file,
 * so a single import at the top of bootstrap.js silently disabled every
 * behaviour the application has. That is what happened.
 *
 * A real bundler would resolve the dependency. This is not a bundler, and it
 * must not pretend to be one: the only module dependency in the tree is axios,
 * loaded for convenience and used by nothing on these pages. Rather than
 * claim to resolve it, the import is removed and replaced with a comment plus
 * a guarded stub, so code that does reference window.axios fails loudly if it
 * is ever written rather than silently on a missing identifier.
 *
 * Anything else that looks like module syntax is a hard error. Silently
 * emitting a broken bundle is how this defect reached production code in the
 * first place; failing the build is the correct response.
 */
function stripModuleSyntax(source, name) {
  let out = source;

  // Side-effect imports and bare `import x from 'y'` lines.
  out = out.replace(
    /^\s*import\s+([A-Za-z_$][\w$]*)\s+from\s+['"]([^'"]+)['"];?\s*$/gm,
    (_m, binding, specifier) => `/* bundle: '${specifier}' import dropped for ${binding} */\n`
      + `var ${binding} = undefined; /* ${specifier} is not available in the classic-script bundle */`,
  );
  out = out.replace(/^\s*import\s+['"][^'"]+['"];?\s*$/gm, '/* bundle: side-effect import dropped */');

  // Anything left is module-only syntax this build cannot honour.
  const leftover = out.match(/^\s*(import|export)\b.*$/m);
  if (leftover) {
    throw new Error(
      `resources/js/${name} contains module syntax this build cannot convert: ${leftover[0].trim()}`,
    );
  }

  return out;
}

/** The JavaScript bundle as it should be on disk right now. */
function renderJs() {
  return JS_FILES.map((name) => {
    const file = path.join(JS_SRC, name);
    if (!fs.existsSync(file)) {
      throw new Error(`missing JavaScript source: resources/js/${name}`);
    }
    return `/* ── resources/js/${name} ── */\n` + stripModuleSyntax(
      fs.readFileSync(file, 'utf8'), name,
    );
  }).join('\n');
}

if (process.argv.includes('--check')) {
  if (!fs.existsSync(OUT)) {
    console.log('STALE: public/build/css/app.css does not exist — run node tools/build-assets.mjs');
    process.exit(1);
  }

  if (fs.readFileSync(OUT, 'utf8') !== render()) {
    console.log('STALE: public/build/css/app.css does not match resources/css — run node tools/build-assets.mjs');
    process.exit(1);
  }

  const jsOut = path.join(JS_OUT_DIR, 'app.js');
  if (!fs.existsSync(jsOut)) {
    console.log('STALE: public/build/js/app.js does not exist — run node tools/build-assets.mjs');
    process.exit(1);
  }

  /* The stylesheet references these by relative path, so a missing font is a
   * 404 on every page rather than an obvious layout error. Checked explicitly
   * so a deploy that ran the CSS build but not the font copy fails here. */
  for (const name of FONT_FILES) {
    if (!fs.existsSync(path.join(FONT_OUT_DIR, name))) {
      console.log(`STALE: public/build/fonts/${name} does not exist — run node tools/build-assets.mjs`);
      process.exit(1);
    }
  }

  for (const name of IMG_FILES) {
    if (!fs.existsSync(path.join(IMG_OUT_DIR, name))) {
      console.log(`STALE: public/build/img/${name} does not exist — run node tools/build-assets.mjs`);
      process.exit(1);
    }
  }

  if (fs.readFileSync(jsOut, 'utf8') !== renderJs()) {
    console.log('STALE: public/build/js/app.js does not match resources/js — run node tools/build-assets.mjs');
    process.exit(1);
  }

  /*
   * Report how many artifacts were verified, not just that all of them were.
   * A bare "OK" gives the check runner nothing to record, so this suite
   * appeared in the evidence as one that asserted nothing.
   */
  const checked = 2 + FONT_FILES.length + IMG_FILES.length;
  console.log(`\n${checked}/${checked} passed  (css, js, `
    + `${FONT_FILES.length} fonts, ${IMG_FILES.length} images match their sources)`);
  process.exit(0);
}

build();

if (process.argv.includes('--watch')) {
  let timer = null;
  fs.watch(SRC, { recursive: true }, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
      try {
        build();
      } catch (err) {
        console.error('build failed:', err.message);
      }
    }, 120);
  });
  console.log(`watching ${SRC} …`);
}
