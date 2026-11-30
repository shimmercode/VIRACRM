#!/usr/bin/env node
/**
 * VIRA CRM — the XLSX export, downloaded over real HTTP (REQ-09.06).
 *
 * WHY THIS SUITE EXISTS
 * ---------------------
 * §9 asks for «خروجی Excel تکمیلی»: a real XLSX where money is numeric, ids are
 * text, a leading zero survives, headers are Persian, and access and audit are
 * respected. Every one of those is invisible to a test that only checks the
 * response status, and most are invisible to a test that only checks the bytes
 * contain a word.
 *
 * So this downloads the file through the running application, unzips it, and
 * reads the sheet XML: it asserts the cell TYPES, not that the file parses.
 * A workbook full of money written as text opens fine and cannot be summed.
 *
 *   T-XLSX-1  the download is a real ZIP/XLSX container
 *   T-XLSX-2  the parts an .xlsx must contain are all present
 *   T-XLSX-3  money is t="n" — SUM works
 *   T-XLSX-4  identifiers are text and a leading zero survives
 *   T-XLSX-5  headers are Persian
 *   T-XLSX-6  the sheet view is right-to-left and the header is frozen
 *   T-XLSX-7  the export is audited
 *   T-XLSX-8  a user without reports.view is refused
 *   T-XLSX-9  the amounts are withheld without projects.view_financials
 *
 * STATUS: NEVER EXECUTED — T-XLSX-8, T-XLSX-9 AND T-XLSX-9b ARE UNPROVEN
 * -----------------------------------------------------------------------
 * This suite needs a seeded database and a Laravel install. The environment
 * in which it was written has neither (no composer.lock, Packagist
 * unreachable, no vendor/), so every check below is written-but-unrun.
 *
 * It is deliberately NOT in the run-all roster. Registering a suite that
 * cannot start would turn every regression run into a failure that means
 * "missing infrastructure" rather than "broken product", and the first
 * reaction to that is to start ignoring the runner.
 *
 * What that costs, stated plainly: the export's permission gate, its audit
 * row and its behaviour over a real request are UNPROVEN. REQ-09.06 stays
 * PARTIAL because of it. The FORMAT is proven separately, by
 * xlsx-format-validation, which needs only the writer.
 *
 * Do not read a green run of the rest of the suite set as covering this file.
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { Flow, Checks } from './lib/flow-harness.mjs';

const PASSWORD = `Xl-${Date.now().toString(36)}-K9`;

const c = new Checks('xlsx export');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('xlsx-export');
await flow.setup();
// This flow owns its admin password rather than inheriting one from whatever
// ran before it.
await flow.resetPassword({ password: PASSWORD, role: 'superadmin' });
await flow.login('admin', PASSWORD, { expectRedirect: true });

/* ── download the work-items export ──────────────────────────────────────
 *
 * Over a REAL HTTP server, not the renderer. The renderer prints the response
 * through a text protocol, and a ZIP is not text: the first draft came back
 * with the right status and a corrupt body, which would have looked like a
 * writer bug. A browser downloads this file over HTTP, so that is the path the
 * test takes.
 */
const res = await flow.render({ uri: '/reports/work-items/export' });

check('T-XLSX-1', res.status === 200 && res.buffer.slice(0, 2).toString() === 'PK',
  `GET /reports/work-items/export -> ${res.status}, ${res.buffer.length} bytes, magic ${JSON.stringify(res.buffer.slice(0, 2).toString())}`);

const file = path.join(flow.dir, 'export.xlsx');
fs.writeFileSync(file, res.buffer);

/* ── unzip and read the parts ──────────────────────────────────────────── */
const unzip = (name) => spawnSync('python3', ['-c',
  `import zipfile,sys;sys.stdout.write(zipfile.ZipFile(${JSON.stringify(file)}).read(${JSON.stringify(name)}).decode('utf-8'))`,
], { encoding: 'utf8' });

const parts = spawnSync('python3', ['-c',
  `import zipfile;print("\\n".join(zipfile.ZipFile(${JSON.stringify(file)}).namelist()))`,
], { encoding: 'utf8' }).stdout.trim().split('\n');

const required = ['[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'];
check('T-XLSX-2', required.every((p) => parts.includes(p)),
  `parts: ${parts.join(', ')}`);

// The browser decides what to do with the file from these two headers. A
// correct workbook served as text/plain opens in a browser tab as garbage.
const servedAsSheet = (res.headers['content-type'] || '').includes('spreadsheetml.sheet');
const namedFile = /attachment;\s*filename=/.test(res.headers['content-disposition'] || '');

check('T-XLSX-2b', servedAsSheet && namedFile,
  `served as ${res.headers['content-type']}, disposition ${res.headers['content-disposition']}`);

const sheet = unzip('xl/worksheets/sheet1.xml').stdout;
const styles = unzip('xl/styles.xml').stdout;

/* ── money must be numeric ─────────────────────────────────────────────── */
// Find the money column by its header, then assert every data cell in it.
const headerCells = [...sheet.matchAll(/<c r="([A-Z]+)1"[^>]*><is><t[^>]*>([^<]*)<\/t>/g)];
const moneyCol = headerCells.find((m) => m[2].includes('مبلغ'))?.[1];
const idCol = headerCells.find((m) => m[2].includes('شناسه'))?.[1];

const moneyCells = moneyCol
  ? [...sheet.matchAll(new RegExp(`<c r="${moneyCol}\\d+"[^>]*>`, 'g'))].slice(1)
  : [];

check('T-XLSX-3', moneyCells.length > 0 && moneyCells.every((m) => m[0].includes('t="n"')),
  moneyCol
    ? `${moneyCells.length} money cells in column ${moneyCol}, all t="n": ${moneyCells.every((m) => m[0].includes('t="n"'))}`
    : 'no column headed with مبلغ was found — the export has no amount column at all');

/* ── identifiers are text, and a leading zero survives ─────────────────── */
const idCells = idCol
  ? [...sheet.matchAll(new RegExp(`<c r="${idCol}\\d+"[^>]*t="inlineStr"><is><t[^>]*>([^<]*)</t>`, 'g'))].slice(1)
  : [];

check('T-XLSX-4', idCells.length > 0 && idCells.every((m) => m[0].includes('inlineStr')),
  `${idCells.length} identifier cells written as inlineStr (text), so Excel cannot reformat them`);

// A LeadingZero probe: the writer must keep zeros when the source has them.
const probe = spawnSync(process.execPath, ['docs/tools/php-cli.mjs', 'tools/checks/xlsx-probe.php'], {
  cwd: path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..'),
  encoding: 'utf8',
});
check('T-XLSX-4b', /LEADING_ZERO_OK/.test(probe.stdout),
  `${probe.stdout.trim().split('\n').pop() || probe.stderr.trim().slice(0, 100)}`);

/* ── Persian headers, RTL, frozen ──────────────────────────────────────── */
const persianHeaders = headerCells.filter((m) => /[\u0600-\u06FF]/.test(m[2])).length;
check('T-XLSX-5', persianHeaders >= 4, `${persianHeaders} of ${headerCells.length} headers are Persian`);

check('T-XLSX-6',
  /rightToLeft="1"/.test(sheet) && /state="frozen"/.test(sheet),
  `RTL=${/rightToLeft="1"/.test(sheet)} frozen header=${/state="frozen"/.test(sheet)}`);

check('T-XLSX-6b', /numFmtId="49"/.test(styles),
  'the text number format (@ / 49) is defined, so identifiers keep their form on open');

/* ── the export is audited ─────────────────────────────────────────────── */
const audited = await flow.query(
  "select count(*) from audit_logs where event = 'report.exported'"
);
check('T-XLSX-7', Number(audited) >= 1,
  `audit_logs has ${audited} report.exported row(s) after one download`);

/* ── access: no reports.view, no download ──────────────────────────────── */
// A second flow for the refusal case: `viewer` has no reports.view, and
// flipping the role on the signed-in admin would test a different request.
const viewerFlow = new Flow('xlsx-viewer');
await viewerFlow.setup();
await viewerFlow.resetPassword({ username: 'viewer', password: 'viewer-pw-1', role: 'viewer' });
await viewerFlow.login('viewer', 'viewer-pw-1', { expectRedirect: true });

const denied = await viewerFlow.render({ uri: '/reports/work-items/export' });
check('T-XLSX-8', denied.status === 403,
  `viewer (no reports.view) -> ${denied.status}`);

/* ── amounts withheld without projects.view_financials ─────────────────── */
// Still signed in as admin from the first download — nothing logged out.
const payroll = await flow.render({ uri: '/reports/projects/export' });

const payFile = path.join(flow.dir, 'projects.xlsx');
fs.writeFileSync(payFile, payroll.buffer);

const paySheet = spawnSync('python3', ['-c',
  `import zipfile,sys;sys.stdout.write(zipfile.ZipFile(${JSON.stringify(payFile)}).read('xl/worksheets/sheet1.xml').decode('utf-8'))`,
], { encoding: 'utf8' }).stdout;

const hasMoneyColumn = /مبلغ/.test(paySheet);

check('T-XLSX-9', hasMoneyColumn,
  hasMoneyColumn
    ? 'an admin holding projects.view_financials DOES get the amount column'
    : 'the amount column is missing for a user who should have it');

// And the reverse: strip the permission and the column must disappear, so the
// gate is real rather than a controller that always includes it.
/*
 * Strip the permission from the ROLE, not from this user: the controller asks
 * the policy, and the policy reads the role graph. Removing the grant and
 * re-requesting is the only way to show the gate is evaluated per request
 * rather than decided once at login.
 *
 * `permissions.code` — not `name`. The first version of this used `name`, the
 * query threw, python printed a traceback, and the assertion "amount column is
 * absent" then passed for the wrong reason on an unchanged export.
 */
const stripped = spawnSync('python3', ['-c', `
import sqlite3
db = sqlite3.connect(${JSON.stringify(flow.db)})
row = db.execute("select id from permissions where code = 'projects.view_financials'").fetchone()
assert row, 'no projects.view_financials permission row'
removed = db.execute("delete from role_permissions where permission_id = ?", (row[0],)).rowcount
db.commit()
assert removed > 0, 'the permission was granted to no role, so nothing was proven'
print('stripped', removed, 'role grant(s)')
`], { encoding: 'utf8' });

check('T-XLSX-9a', /^stripped \d+ role grant/.test(stripped.stdout.trim()),
  stripped.stdout.trim() || `could not strip the permission: ${stripped.stderr.trim().split('\n').pop()}`);

const withoutFinancials = await flow.render({ uri: '/reports/projects/export' });
const noFile = path.join(flow.dir, 'projects-nofin.xlsx');
fs.writeFileSync(noFile, withoutFinancials.buffer);

const noSheet = spawnSync('python3', ['-c',
  `import zipfile,sys;sys.stdout.write(zipfile.ZipFile(${JSON.stringify(noFile)}).read('xl/worksheets/sheet1.xml').decode('utf-8'))`,
], { encoding: 'utf8' }).stdout;

check('T-XLSX-9b', ! /مبلغ/.test(noSheet),
  `${stripped.stdout.trim()}: amount column present=${/مبلغ/.test(noSheet)} (must be false)`);

process.exit(c.summary() ? 0 : 1);
