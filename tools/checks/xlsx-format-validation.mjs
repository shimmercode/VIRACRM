#!/usr/bin/env node
/**
 * VIRA CRM — the XLSX FORMAT, checked by a foreign reader (REQ-09.06).
 *
 * WHY A SECOND SUITE
 * ------------------
 * xlsx-flow.mjs downloads the export through the application and inspects the
 * sheet XML. That proves the application serves the right bytes, but the
 * assertions are written by the same person who wrote the writer: if the
 * writer emits `<v>` where the format wants `<is><t>`, a test that greps for
 * `<v>` agrees with it and Excel disagrees.
 *
 * This suite takes the opposite approach. It builds workbooks from fixed
 * fixtures, then hands them to **openpyxl** — a completely independent
 * implementation that knows nothing about this code base — and asserts what an
 * Excel-compatible reader sees. openpyxl was chosen because it is strict about
 * the parts of the specification that matter here: cell data types are its
 * model, so "money is a number" and "an identifier is text" are first-class
 * questions rather than string matching.
 *
 * WHAT IT CANNOT DO
 * -----------------
 * openpyxl is not Excel. Passing here means the file is valid OOXML and a
 * conforming reader interprets the types as intended. It does NOT mean a human
 * opened it in Acrobat-adjacent desktop software and saw a correct page; that
 * verification is recorded separately as a manual step.
 *
 * IF OPENPYXL IS ABSENT
 * ---------------------
 * The suite reports BLOCKED and exits non-zero — it never passes by skipping.
 * `required` matters: a format check that quietly no-ops when its dependency
 * is missing is worse than no check, because it reports green.
 */
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const c = new Checks('xlsx format');

/** Where a throwaway virtualenv with openpyxl lives, if one does. */
const PYTHONS = [
  process.env.VIRA_XLSX_PYTHON,
  '/tmp/xlsxenv/bin/python',
].filter(Boolean);

const python = PYTHONS.find((p) => fs.existsSync(p));

if (!python) {
  console.log('BLOCKED  openpyxl is not available');
  console.log('         install it with: python3 -m venv /tmp/xlsxenv && /tmp/xlsxenv/bin/pip install openpyxl');
  console.log('         a format check that skips silently would report green, so this is a failure.');
  process.exit(1);
}

const hasOpenpyxl = spawnSync(python, ['-c', 'import openpyxl'], { encoding: 'utf8' }).status === 0;

if (!hasOpenpyxl) {
  console.log(`BLOCKED  ${python} exists but has no openpyxl`);
  process.exit(1);
}

const outDir = fs.mkdtempSync(path.join(os.tmpdir(), 'vira-xlsx-'));
const fixtures = path.join(ROOT, 'tools/checks/xlsx-fixtures.php');

/* ── build the fixtures with the real writer ─────────────────────────────── */
const built = spawnSync(
  process.execPath,
  [path.join(ROOT, 'docs/tools/php-cli.mjs'), fixtures, outDir],
  { cwd: ROOT, encoding: 'utf8', env: { ...process.env } },
);

const genOut = `${built.stdout || ''}${built.stderr || ''}`;

c.check('T-XLSXF-fixtures',
  /GEN_OK/.test(genOut),
  /GEN_OK/.test(genOut)
    ? `five fixtures written to a temp dir`
    : `fixture generation failed: ${genOut.trim().split('\n').slice(-3).join(' / ')}`);

if (!/GEN_OK/.test(genOut)) {
  process.exit(c.summary() ? 0 : 1);
}

/* ── let openpyxl do the judging ─────────────────────────────────────────── */
const judge = spawnSync(python, [path.join(ROOT, 'tools/checks/xlsx-assert.py'), outDir], {
  cwd: ROOT,
  encoding: 'utf8',
});

const lines = `${judge.stdout || ''}`.trim().split('\n').filter(Boolean);

for (const line of lines) {
  const m = line.match(/^(PASS|FAIL)\s+(\S+)\s*(.*)$/);
  if (!m) continue;
  c.check(`T-XLSXF-${m[2]}`, m[1] === 'PASS', m[3]);
}

if (lines.length === 0) {
  c.check('T-XLSXF-ran', false,
    `the validator produced no output: ${(judge.stderr || '').trim().split('\n').pop()}`);
}

fs.rmSync(outDir, { recursive: true, force: true });
process.exit(c.summary() ? 0 : 1);
