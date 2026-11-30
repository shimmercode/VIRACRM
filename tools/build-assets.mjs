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
const JS_FILES = ['bootstrap.js', 'table-cards.js', 'app.js'];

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

  /* Concatenated in dependency order: bootstrap first, app last. None of them
   * is an ES module, so concatenation is faithful — the same assumption the
   * stylesheet build already makes. */
  fs.mkdirSync(JS_OUT_DIR, { recursive: true });
  const parts = JS_FILES.map((name) => {
    const file = path.join(JS_SRC, name);
    if (!fs.existsSync(file)) {
      throw new Error(`missing JavaScript source: resources/js/${name}`);
    }
    return `/* ── resources/js/${name} ── */\n` + fs.readFileSync(file, 'utf8');
  });

  const js = parts.join('\n');
  fs.writeFileSync(path.join(JS_OUT_DIR, 'app.js'), js, 'utf8');

  const jsKb = (Buffer.byteLength(js) / 1024).toFixed(1);
  console.log(`built public/build/js/app.js — ${jsKb} KB`);
}

/** The JavaScript bundle as it should be on disk right now. */
function renderJs() {
  return JS_FILES.map((name) => {
    const file = path.join(JS_SRC, name);
    if (!fs.existsSync(file)) {
      throw new Error(`missing JavaScript source: resources/js/${name}`);
    }
    return `/* ── resources/js/${name} ── */\n` + fs.readFileSync(file, 'utf8');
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

  if (fs.readFileSync(jsOut, 'utf8') !== renderJs()) {
    console.log('STALE: public/build/js/app.js does not match resources/js — run node tools/build-assets.mjs');
    process.exit(1);
  }

  console.log('OK: public/build/css/app.css and public/build/js/app.js match their sources');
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
