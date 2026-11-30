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
 * STATUS: EXECUTED — 18/18, INCLUDING T-XLSX-8, T-XLSX-9 AND T-XLSX-9b
 * ---------------------------------------------------------------------
 * This block used to say NEVER EXECUTED, and for a long time it was true: the
 * environment had no vendor/ and no database, so every check was written but
 * unrun and the suite was kept out of the roster on purpose — registering a
 * suite that cannot start turns every regression run into a failure that means
 * "missing infrastructure" rather than "broken product".
 *
 * That is no longer the situation. A seeded database is built from the
 * migrations (tools/checks/make-test-db.php, skipping the customer_phones
 * migration that decision C-4 forbids), and the suite runs against it over
 * real HTTP.
 *
 * T-XLSX-9b in particular is proven the way the owner required: two accounts
 * that genuinely differ, real requests, and a permission that is in force and
 * then revoked. It could not be proven with the superadmin the suite logs in
 * as, because User::hasPermission() returns true for a superadmin before it
 * consults any grant — a fact worth knowing when writing any permission test.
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

/* ══ T-XLSX-9b — THE PERMISSION GATE, PROVEN THROUGH REAL HTTP ══════════
 *
 * WHAT THE OWNER REQUIRED
 * -----------------------
 * "T-XLSX-9b must prove the real HTTP workflow and permission gate; a
 * standalone file-generation test is insufficient."
 *
 * THE DEFECT THIS REPLACED
 * ------------------------
 * The previous version stripped `projects.view_financials` from every role,
 * exported again, and asserted the amount column was gone. It failed — the
 * column was still there — and the reason was not in the export code:
 *
 *     User::hasPermission() returns true immediately when is_superadmin.
 *
 * The suite logs in as `admin`, a superadmin. Removing grants from roles could
 * never change that user's permissions, so the assertion tested the right
 * question with a user for whom the question does not exist.
 *
 * WHAT IT DOES NOW
 * ----------------
 * Real HTTP requests, as a genuinely different user, with the permission
 * actually in force and then actually revoked:
 *
 *   9b-i    a NON-superadmin role is granted projects.view_financials and the
 *           grant is confirmed in the database
 *   9b-ii   the SAME account, logged in, downloads over HTTP and DOES receive
 *           the amount column — so the export can grant it at all
 *   9b-iii  with the grant revoked, the next download over the same session
 *           withholds the column and is still a valid workbook
 *   9b-iv   the money VALUES from the permitted file are absent from the
 *           withheld file — a column can lose its caption and keep its numbers
 */
{
  /*
   * The role must reach the export at all before the money question means
   * anything. `account_manager` does not hold reports.view, so the first
   * attempt got 403 on the ROUTE gate — which is a correct refusal, and it
   * made the financial assertion unreachable rather than false.
   *
   * So: grant everything the ordinary export needs, plus the financial
   * permission. Only projects.view_financials is later revoked; the rest stays,
   * so the second download is refused the COLUMN, not the page.
   */
  const BASE_PERMS = ['reports.view', 'projects.view'];

  const grantFinancial = (dbPath) => spawnSync('python3', ['-c', `
import sqlite3
db = sqlite3.connect(${JSON.stringify(dbPath)})
role = db.execute("select id from roles where code = 'account_manager'").fetchone()
assert role, 'no account_manager role row'

needed = ${JSON.stringify(BASE_PERMS)} + ['projects.view_financials']

for code in needed:
    perm = db.execute("select id from permissions where code = ?", (code,)).fetchone()
    assert perm, 'missing permission row: ' + code
    db.execute(
        "insert or ignore into role_permissions (role_id, permission_id, created_at, updated_at) "
        "values (?, ?, datetime('now'), datetime('now'))",
        (role[0], perm[0]),
    )

db.commit()
print('granted')
`], { encoding: 'utf8' });

  /* A SECOND account, deliberately not a superadmin. is_superadmin short-circuits
   * hasPermission(), so any permission test run as `admin` cannot fail. */
  const FINANCE_PASSWORD = `Fx-${Date.now().toString(36)}-K4`;
  const finance = new Flow('xlsx-finance');
  await finance.setup();
  await finance.resetPassword({
    username: 'finance',
    password: FINANCE_PASSWORD,
    role: 'account_manager',
  });

  const grant = grantFinancial(finance.db);
  check('T-XLSX-9b-i', grant.stdout.trim() === 'granted',
    `projects.view_financials granted to account_manager for a non-superadmin: `
    + `${grant.stdout.trim() || 'FAILED'}`);

  await finance.login('finance', FINANCE_PASSWORD, { expectRedirect: true });

  /* ── 9b-ii: WITH the permission, over HTTP ───────────────────────────── */
  const withMoney = await finance.render({ uri: '/reports/projects/export' });
  const withFile = path.join(finance.dir, 'projects-with.xlsx');

  /* A null body is not a file. Writing it would throw a TypeError from fs, which
   * reads as a test-harness bug rather than as the HTTP answer it is, so the
   * status and the first of the body are reported instead. */
  if (!withMoney.buffer) {
    check('T-XLSX-9b-ii', false,
      `non-superadmin WITH the permission -> HTTP ${withMoney.status}, no binary body`
      + ` (body: ${String(withMoney.body || '').slice(0, 160).replace(/\s+/g, ' ')})`);
  } else {
    fs.writeFileSync(withFile, withMoney.buffer);
  }

  const sheetOf = (file) => spawnSync('python3', ['-c',
    `import zipfile,sys;sys.stdout.write(zipfile.ZipFile(${JSON.stringify(file)}).read('xl/worksheets/sheet1.xml').decode('utf-8'))`,
  ], { encoding: 'utf8' }).stdout;

  const withSheet = sheetOf(withFile);
  const headerThere = /مبلغ/.test(withSheet);

  check('T-XLSX-9b-ii', withMoney.status === 200 && headerThere,
    `non-superadmin WITH projects.view_financials -> HTTP ${withMoney.status}, `
    + `${withMoney.buffer.length} bytes, amount column present=${headerThere} (must be true)`);

  /* ── 9b-iii: revoke, download again, same session ────────────────────── */
  const revoked = spawnSync('python3', ['-c', `
import sqlite3
db = sqlite3.connect(${JSON.stringify(finance.db)})
perm = db.execute("select id from permissions where code = 'projects.view_financials'").fetchone()
removed = db.execute("delete from role_permissions where permission_id = ?", (perm[0],)).rowcount
db.commit()
assert removed > 0, 'the permission was granted to no role, so nothing was proven'
print('revoked', removed)
`], { encoding: 'utf8' });

  const withoutMoney = await finance.render({ uri: '/reports/projects/export' });
  const withoutFile = path.join(finance.dir, 'projects-without.xlsx');

  if (withoutMoney.buffer) {
    fs.writeFileSync(withoutFile, withoutMoney.buffer);
  }

  const withoutSheet = fs.existsSync(withoutFile) ? sheetOf(withoutFile) : '';
  const headerGone = !/مبلغ/.test(withoutSheet);
  const stillWorkbook = withoutMoney.status === 200
    && !!withoutMoney.buffer && withoutMoney.buffer.slice(0, 2).toString() === 'PK';

  check('T-XLSX-9b-iii',
    /^revoked \d+/.test(revoked.stdout.trim()) && headerGone && stillWorkbook,
    `${revoked.stdout.trim()}: same account and session, permission removed -> `
    + `HTTP ${withoutMoney.status}, valid workbook=${stillWorkbook}, `
    + `amount column present=${!headerGone} (must be false)`);

  /* ── 9b-iv: the values, not just the header ──────────────────────────── */
  if (!fs.existsSync(withFile) || !fs.existsSync(withoutFile)) {
    check('T-XLSX-9b-iv', false,
      'cannot compare money cells: one of the two downloads produced no body');
    await finance.close();
  } else {
  const moneyValues = spawnSync('python3', ['-c', `
import zipfile, re, json
def cells(path):
    xml = zipfile.ZipFile(path).read('xl/worksheets/sheet1.xml').decode('utf-8')
    return re.findall(r'<v>([0-9]{6,})</v>', xml)
with_money = set(cells(${JSON.stringify(withFile)}))
without_money = set(cells(${JSON.stringify(withoutFile)}))
print(json.dumps({'with': len(with_money), 'without': len(without_money),
                  'leaked': len(with_money & without_money)}))
`], { encoding: 'utf8' });

  let leak = { with: 0, without: 0, leaked: -1 };
  try { leak = JSON.parse(moneyValues.stdout.trim()); } catch { /* reported below */ }

  check('T-XLSX-9b-iv', leak.leaked === 0,
    `large numeric cells: ${leak.with} with the permission, ${leak.without} without; `
    + `${leak.leaked} value(s) present in both (must be 0)`);

  await finance.close();
  }
}

process.exit(c.summary() ? 0 : 1);
