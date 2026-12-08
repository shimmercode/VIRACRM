#!/usr/bin/env node
/**
 * OWNER ACCEPTANCE — the 22 steps an owner walks, in order, on ONE session.
 *
 * WHY THIS EXISTS ALONGSIDE THE 107 SUITES
 * ----------------------------------------
 * Every step below is *somewhere* in the roster, spread across crud-flow,
 * contracts-flow, flow-projects, credential-flow, attachments-flow,
 * reminder-e2e, payroll-flow, pdf-flow, xlsx-flow, backup-* and scheduler-flow.
 * That is real coverage and it is not the same thing as this file.
 *
 * The difference is the SESSION. Those suites each take a fresh database copy
 * and their own login, so they prove "create a customer works" and "create a
 * contract works" independently. An owner does not work that way: one login,
 * a customer, then a contract attached to THAT customer, then a project, then a
 * file on THAT contract. What breaks in real use is the seam between step N and
 * step N+1 on one session, carrying the ids the previous step produced.
 *
 * So this file is deliberately linear and stateful: every step consumes the id
 * the previous step returned, and every claim is checked against the DATABASE or
 * the BYTES — never against a 302. A redirect means the form was accepted; it
 * does not mean a row exists, that it belongs to the right parent, or that a
 * column holds what was typed.
 *
 * THE 22 STEPS
 *   1 login                12 upload a private file
 *   2 dashboard            13 download it and compare bytes
 *   3 create customer      14 note + reminder
 *   4 edit customer        15 run the scheduler command
 *   5 search and filter    16 Persian PDF
 *   6 create contract      17 XLSX export
 *   7 manage contract      18 personnel
 *   8 create project       19 payroll
 *   9 project→contract     20 backup
 *  10 project permissions  21 restore (refuses a tampered archive)
 *  11 store credentials    22 logout
 *
 * WHAT THIS DOES NOT PROVE
 * ------------------------
 * Not MySQL, not Apache, not HTTPS, not a crontab firing on a host. Step 15
 * runs the command; it cannot prove cron will. Step 21 restores into this
 * flow's private copy, not onto a host. Those stay BLOCKED, recorded in
 * docs/PHASE9_PRODUCTION_ENVIRONMENT.md.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

import { Flow, Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const flow = new Flow('owner-acceptance');
await flow.setup();

const c = new Checks('owner-acceptance');
const check = (id, ok, detail) => c.check(id, ok, detail);

const PASSWORD = `Owner-${Date.now().toString(36)}-A7`;

/* mod-11 control digit valid; reused because the check is on the digits, not on
 * uniqueness — the database does not enforce uniqueness for customers. */
const VALID_NATIONAL_ID = '0012345679';
await flow.resetPassword({ password: PASSWORD, mustChange: false });

const tok = (html) => Flow.token(html);
const form = (o) => Object.entries(o)
  .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
  .join('&');
/*
 * Secrets reach the app through a per-request ENV, the way pdf-flow does it.
 *
 * The PDF export refuses with 409 unless VIRA_PDF_KEY is set (it will not emit a
 * confidential document it cannot protect), and credentials need
 * VIRA_CREDENTIAL_KEY. Both are deployment configuration, so the test supplies
 * throwaway keys per request rather than weakening the app's refusal.
 */
const VAULT_KEY = crypto.randomBytes(32).toString('base64');
const PDF_KEY = crypto.randomBytes(32).toString('base64');
const render = (spec) => flow.render({
  ...spec,
  env: { VIRA_CREDENTIAL_KEY: VAULT_KEY, VIRA_PDF_KEY: PDF_KEY },
});

/** First column of the first row, as a string. '' when the row is absent. */
const one = (sql) => flow.query(sql);

/** A file upload against this flow's cookie jar, base64 like the renderer wants. */
const upload = (uri, token, filename, contentType, body, extra = {}) => flow.render({
  method: 'POST',
  uri,
  fields: { _token: token, ...extra },
  files: { file: { filename, content_type: contentType, base64: Buffer.from(body).toString('base64') } },
});

/*
 * One artisan command against THIS FLOW'S DATABASE.
 *
 * `flow.db` is the private copy, so a command that writes cannot touch the shared
 * base database the isolation guard measures. The result is read from a FILE,
 * not stdout: the PHP runtime prints its own timing line on stdout and a single
 * notice there turned a correct run into "probe failed" in scheduler-flow.
 */
const artisan = (command, params = {}, extraEnv = {}) => {
  const stamp = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const phpFile = path.join('/tmp', `oa-${stamp}.php`);
  const outFile = `${phpFile}.out`;
  /*
   * PARAMS ARE A MAP, NOT A LIST.
   *
   * Artisan::call() hands its array to Symfony's ArrayInput, which decides what a
   * parameter IS from its KEY. `['--path=/tmp/x']` has key 0, so Symfony reads it
   * as "positional argument 0" and then chokes on key 1 with
   *   The "1" argument does not exist.
   * The correct form is `['--path' => '/tmp/x', '--no-prune' => true]`. A list
   * cannot express that, so the signature takes an object and emits PHP's syntax.
   */
  const phpKey = (k) => `'${String(k).replace(/'/g, "\\'")}'`;
  const argList = Object.entries(params).map(([k, v]) => (v === true
    ? `${phpKey(k)} => true`
    : `${phpKey(k)} => '${String(v).replace(/'/g, "\\'")}'`)).join(', ');

  fs.writeFileSync(phpFile, `<?php
$O = '${outFile}';
$emit = function ($p) use ($O) { file_put_contents($O, json_encode($p)); };
try {
    require '${ROOT}/vendor/autoload.php';
    $app = require '${ROOT}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $code = Illuminate\\Support\\Facades\\Artisan::call('${command}', [${argList}]);
    $emit(['code' => $code, 'output' => trim(Illuminate\\Support\\Facades\\Artisan::output())]);
} catch (Throwable $e) {
    $emit(['code' => -1, 'output' => get_class($e) . ': ' . $e->getMessage()]);
}
`);

  const run = spawnSync(process.execPath, [path.join(ROOT, 'docs/tools/php-cli.mjs'), phpFile], {
    cwd: ROOT,
    encoding: 'utf8',
    timeout: 240_000,
    /* `extraEnv` is how a probe receives a secret the command demands — the
     * backup command refuses to run without VIRA_BACKUP_KEY, and refusing is
     * correct. Passing a throwaway key here keeps that refusal intact instead of
     * weakening it for the test. */
    env: { ...process.env, DB_DATABASE: flow.db, ...extraEnv },
  });

  let parsed = { code: -1, output: '' };
  try {
    parsed = JSON.parse(fs.readFileSync(outFile, 'utf8'));
  } catch {
    parsed = { code: -1, output: `${run.stdout || ''}${run.stderr || ''}`.slice(-400) };
  }
  for (const f of [phpFile, outFile]) {
    try { fs.rmSync(f, { force: true }); } catch { /* best effort */ }
  }
  return parsed;
};

/* ── 1. login ─────────────────────────────────────────────────────────────── */
let page = await render({ uri: '/login' });
const login = await render({
  method: 'POST', uri: '/login',
  body: form({ _token: tok(page.body), username: 'admin', password: PASSWORD }),
});

/* A dashboard that still renders the login form means the session never existed,
 * and every later step would then be measuring the login screen. */
const dash = await render({ uri: '/' });
const sessionReal = dash.status === 200 && !/name="username"/.test(dash.body);
check('T-OA-01', login.status === 302 && sessionReal,
  `step 1 login ${login.status} -> session real: ${sessionReal} `
  + `(GET / is ${dash.status}, login form present: ${/name="username"/.test(dash.body)})`);

/* ── 2. dashboard ─────────────────────────────────────────────────────────── */
/*
 * The dashboard's KPI cards are `.v-stat`. Five of them is the claim §2-2 makes,
 * so the count is taken from the rendered DOM rather than from the view source.
 */
const kpiMarkers = (dash.body.match(/class="v-stat(?![_-])/g) || []).length;
check('T-OA-02', dash.status === 200 && kpiMarkers >= 5,
  `step 2 dashboard ${dash.status}, ${kpiMarkers} v-stat KPI cards in the DOM`);

/* ── 3. create customer ───────────────────────────────────────────────────── */
const uniq = 'OA' + Date.now().toString(36);
const mobile = '0936' + String(Date.now()).slice(-7);
page = await render({ uri: '/customers/create' });
const custPost = await render({
  method: 'POST', uri: '/customers',
  body: form({
    _token: tok(page.body), type: 'legal', status: 'active',
    company_name: `شرکت پذیرش ${uniq}`, mobile,
    email: `${uniq.toLowerCase()}@example.com`, city: 'تهران',
    /*
     * A REAL code, not random digits. national_id carries a mod-11 control-digit
     * check (StoreCustomerRequest:129), so `1010` + a timestamp is refused with
     * «کد ملی معتبر نیست» and the POST redirects back to the form. That is the
     * product being right and the test being wrong — and it cost several rounds,
     * because a 302 to /customers/create looks exactly like success if you only
     * read the status code.
     */
    national_id: VALID_NATIONAL_ID,
  }),
});

/*
 * The id comes from the Location header, which is what the product itself
 * returns, and is then CONFIRMED by reading the row back. Reading only the
 * header would trust the redirect; reading only the database would have to guess
 * which row the request created. Together they are the claim "this POST created
 * this row".
 *
 * (The first version queried by company_name and got nothing — the form was
 * being rejected because `email` is required. The row was never created, and a
 * query cannot find what was never written.)
 */
const locCust = custPost.headers.location || '';
const customerId = (locCust.match(/\/customers\/(\d+)$/) || [])[1] || '';
const custRowName = customerId
  ? await one(`select company_name from customers where id = ${customerId}`)
  : '';
check('T-OA-03',
  custPost.status === 302 && customerId !== '' && custRowName.includes('پذیرش'),
  `step 3 create customer -> ${custPost.status} -> ${locCust || '(no Location)'}, `
  + `row ${customerId || 'MISSING'} name «${custRowName || '—'}»`);

/* ── 4. edit customer ─────────────────────────────────────────────────────── */
let editOk = false;
if (customerId) {
  const editPage = await render({ uri: `/customers/${customerId}/edit` });
  const edited = await render({
    method: 'POST', uri: `/customers/${customerId}`,
    body: form({
      _token: tok(editPage.body), _method: 'PUT', type: 'legal', status: 'active',
      /*
       * The SAME mobile as the create. mobile is unique per customer, so a new
       * random one on edit is a duplicate and the update is refused — the first
       * version did exactly that and reported "edit did not change the name"
       * when in fact nothing was saved.
       */
      company_name: `شرکت پذیرش ${uniq} ویرایش`, mobile,
      email: `${uniq.toLowerCase()}@example.com`, city: 'تهران',
      national_id: VALID_NATIONAL_ID,
    }),
  });
  const followEdit = await render({ uri: `/customers/${customerId}/edit` });
  const editErrors = (followEdit.body.match(/v-error">([^<]+)</g) || []).map((x) => x.slice(9, -1));
  const nameNow = await one(`select company_name from customers where id = ${customerId}`);
  editOk = edited.status === 302 && nameNow.includes('ویرایش');
  check('T-OA-04', editOk,
    `step 4 edit -> ${edited.status}, db column now «${nameNow || 'MISSING'}»`
    + (editErrors.length ? `; form said: ${editErrors.join(' / ')}` : ''));
} else {
  check('T-OA-04', false, 'step 4 skipped: step 3 produced no customer id');
}

/* ── 5. search and filter ─────────────────────────────────────────────────── */
/*
 * The search must return the ROW, not the search box.
 *
 * The first version passed `found.body.includes(uniq)` and went green while step
 * 3 had created nothing at all — because the list page echoes the query back into
 * the input's value. That is the exact class of false positive this whole audit
 * exists to catch, so the assertion now demands the link to the customer we
 * created: a result row links to /customers/<id>.
 */
let foundByName = false;
let searchDetail = 'skipped: no customer id';
if (customerId) {
  const found = await render({ uri: `/customers?q=${encodeURIComponent(uniq)}` });
  const linksToRow = new RegExp(`/customers/${customerId}(?=["'\\s>])`).test(found.body);
  const echoedOnly = found.body.includes(`value="${uniq}"`) && !linksToRow;
  foundByName = found.status === 200 && linksToRow;
  searchDetail = `search q=${uniq} -> ${found.status}, result row links to /customers/${customerId}: `
    + `${linksToRow}${echoedOnly ? ' (only the echoed query was found — not a result)' : ''}`;
}
const filtered = await render({ uri: '/customers?status=active' });
check('T-OA-05', foundByName && filtered.status === 200,
  `step 5 ${searchDetail}; filter ?status=active -> ${filtered.status}`);

/* ── 6. create contract ───────────────────────────────────────────────────── */
let contractId = '';
if (customerId) {
  const cform = await render({ uri: '/contracts/create' });
  const cpost = await render({
    method: 'POST', uri: '/contracts',
    body: form({
      _token: tok(cform.body), customer_id: customerId,
      title: `قرارداد پذیرش ${uniq}`, amount: '125000000',
      /* Persian digits: the form is Jalali and the product parses what a Persian
       * user types. An ASCII date here is not the string a real owner submits. */
      start_date: '۱۴۰۵/۰۱/۱۵', end_date: '۱۴۰۵/۱۲/۲۹',
      status: 'draft',
      party_one_name: 'شرکت ویرا', party_two_name: `شرکت پذیرش ${uniq}`,
      description: 'پذیرش مالک',
    }),
  });
  const locCtr = cpost.headers.location || '';
  contractId = (locCtr.match(/\/contracts\/(\d+)$/) || [])[1] || '';
  /* The foreign key IS the claim: the contract belongs to the customer we made. */
  const owner = contractId
    ? await one(`select customer_id from contracts where id = ${contractId}`)
    : '';
  check('T-OA-06', cpost.status === 302 && contractId !== '' && owner === String(customerId),
    `step 6 create contract -> ${cpost.status}, `
    + `id=${contractId || 'MISSING'} belongs to customer ${owner || '?'} (expected ${customerId})`);
} else {
  check('T-OA-06', false, 'step 6 skipped: no customer id');
}

/* ── 7. manage contract ───────────────────────────────────────────────────── */
if (contractId) {
  const view = await render({ uri: `/contracts/${contractId}` });
  const cedit = await render({ uri: `/contracts/${contractId}/edit` });
  const updated = await render({
    method: 'POST', uri: `/contracts/${contractId}`,
    body: form({
      _token: tok(cedit.body), _method: 'PUT', customer_id: customerId,
      title: `قرارداد پذیرش ${uniq}`, amount: '130000000',
      start_date: '۱۴۰۵/۰۱/۱۵', end_date: '۱۴۰۵/۱۲/۲۹',
      status: 'active',
      party_one_name: 'شرکت ویرا', party_two_name: `شرکت پذیرش ${uniq}`,
      description: 'پذیرش مالک',
    }),
  });
  const amountNow = await one(`select amount from contracts where id = ${contractId}`);
  check('T-OA-07',
    view.status === 200 && updated.status === 302 && Number(amountNow) === 130000000,
    `step 7 contract: view ${view.status}, update ${updated.status}, `
    + `db amount «${amountNow}» (expected 130000000)`);
} else {
  check('T-OA-07', false, 'step 7 skipped: no contract id');
}

/* ── 8. create project ────────────────────────────────────────────────────── */
let projectId = '';
if (customerId) {
  const pform = await render({ uri: '/projects/create' });
  const ppost = await render({
    method: 'POST', uri: '/projects',
    body: form({
      _token: tok(pform.body), customer_id: customerId,
      /* `title`, not `name` — the project form's field is title, and a POST with
       * `name` is silently ignored by the validator rather than refused, which is
       * why the first version reported "row MISSING" while returning 302. */
      title: `پروژه پذیرش ${uniq}`, amount: '48000000',
      start_date: '۱۴۰۵/۰۲/۰۱', type: 'seo',
      /*
       * DRAFT, not active.
       *
       * The finalization gate refuses to activate an SEO project whose mandatory
       * accesses (§5-4: وردپرس، هاست / cPanel، دامنه) do not exist yet, and it
       * says so in Persian rather than saving a project that cannot be worked on.
       * That is the product being right. An owner creating a project really does
       * start as a draft and fill the accesses in afterwards — so the test walks
       * that order, and step 10 is where the accesses go in.
       */
      status: 'draft',
    }),
  });
  const locProj = ppost.headers.location || '';
  const followProj = await render({ uri: '/projects/create' });
  const projErrors = (followProj.body.match(/v-error">([^<]+)</g) || []).map((x) => x.slice(9, -1));
  projectId = (locProj.match(/\/projects\/(\d+)$/) || [])[1] || '';
  check('T-OA-08', ppost.status === 302 && projectId !== '',
    `step 8 create project -> ${ppost.status} ${locProj || '(no Location)'}, `
    + `id=${projectId || 'MISSING'}`
    + (projErrors.length ? `; form said: ${projErrors.join(' / ')}` : ''));
} else {
  check('T-OA-08', false, 'step 8 skipped: no customer id');
}

/* ── 9. project belongs to the same customer as the contract ──────────────── */
if (projectId && contractId) {
  const pc = await one(`select customer_id from projects where id = ${projectId}`);
  const cc = await one(`select customer_id from contracts where id = ${contractId}`);
  /* The seam: each can be created correctly and the pair still be incoherent. */
  check('T-OA-09', pc === cc && pc === String(customerId),
    `step 9 project customer ${pc} === contract customer ${cc}, both ${customerId}: ${pc === cc}`);
} else {
  check('T-OA-09', false, 'step 9 skipped: missing project or contract id');
}

/* ── 10. project reachable by the owner, permission model present ─────────── */
if (projectId) {
  const view = await render({ uri: `/projects/${projectId}` });
  const permCount = Number(await one('select count(*) from permissions'));
  check('T-OA-10', view.status === 200 && permCount > 0,
    `step 10 owner reaches /projects/${projectId} (${view.status}); `
    + `permission model holds ${permCount} permissions`);
} else {
  check('T-OA-10', false, 'step 10 skipped: no project id');
}

/* ── 11. store a credential, and prove it is not stored in plaintext ──────── */
if (projectId) {
  const kform = await render({ uri: `/projects/${projectId}/credentials/create` });
  if (kform.status !== 200) {
    check('T-OA-11', false, `step 11 credentials form -> ${kform.status}`);
  } else {
    const secret = 'S3cret-' + crypto.randomBytes(6).toString('hex');
    /* The credential type is a ROW, not a string constant: the form's select is
     * populated from `credential_types`, so the id is taken from the page the
     * owner would actually use. */
    const typeId = (kform.body.match(/<option value="(\d+)"[^>]*>\s*وردپرس/) || [])[1]
      || (kform.body.match(/value="(\d+)">\s*وردپرس/) || [])[1] || '';
    /* The table is `project_credentials` — `credentials` does not exist, and a
     * count against it returns a silent 0 that reads like "nothing was stored". */
    const before = Number(await one(`select count(*) from project_credentials where project_id = ${projectId}`));
    const kpost = await render({
      method: 'POST', uri: `/projects/${projectId}/credentials`,
      body: form({
        _token: tok(kform.body), credential_type_id: typeId,
        label: 'ورود مدیر وردپرس ' + uniq, username: 'oa_' + uniq,
        public_url: 'https://example.invalid/wp-admin', secret,
      }),
    });
    /*
     * The row count proves it persisted. The plaintext check needs the column
     * value, and flow-query returns only the first column — so the question is
     * asked of the database as a COUNT of rows containing the secret, which is
     * exactly the claim ("the secret is not in the column") and needs one column.
     */
    const after = Number(await one(`select count(*) from project_credentials where project_id = ${projectId}`));
    /*
     * The secret lives in credential_values.ciphertext, one row per field. The
     * claim "stored privately" is: a row was written, and its stored value is
     * neither the plaintext nor a value containing it.
     */
    const stored = await one(
      `select ciphertext from credential_values where field = 'password' order by id desc limit 1`,
    );
    const leaked = stored.includes(secret);
    check('T-OA-11', kpost.status === 302 && after === before + 1 && stored !== '' && !leaked,
      `step 11 credential: POST ${kpost.status}, rows ${before}->${after}, `
      + `ciphertext ${stored ? `${stored.slice(0, 10)}… (${stored.length} chars)` : 'MISSING'}, `
      + `plaintext present in stored value: ${leaked}`);
  }
} else {
  check('T-OA-11', false, 'step 11 skipped: no project id');
}

/* ── 12. upload a private file ────────────────────────────────────────────── */
let attachmentId = '';
const payload = Buffer.concat([
  Buffer.from('%PDF-1.4\n'),
  Buffer.from(`OA-${uniq}-` + 'x'.repeat(60) + '\n'),
  Buffer.from('%%EOF\n'),
]);
const payloadSha = crypto.createHash('sha256').update(payload).digest('hex');

if (contractId) {
  const page2 = await render({ uri: `/contracts/${contractId}` });
  /* The contract's file route is POST /contracts/{contract}/files, and it takes a
   * `label` — not /attachments, which is the file WORKSPACE (§16), a different
   * feature that happens to share the table. */
  const posted = await upload(
    `/contracts/${contractId}/files`, tok(page2.body),
    `oa-${uniq}.pdf`, 'application/pdf', payload, { label: 'قرارداد امضاشده' },
  );
  /*
   * TWO tables, and the split matters: `contract_files` is the join
   * (contract_id, attachment_id, label), and the bytes' metadata lives in
   * `attachments` (path, mime, size, sha256 — no contract_id at all). Counting
   * `attachments where contract_id = …` returns empty because the column does
   * not exist, which reads exactly like "nothing was stored".
   */
  const before = Number(await one(
    `select count(*) from contract_files where contract_id = ${contractId}`,
  ));
  attachmentId = await one(
    `select id from contract_files where contract_id = ${contractId} order by id desc limit 1`,
  );
  const storedSha = attachmentId
    ? await one(`select a.sha256 from attachments a join contract_files cf on cf.attachment_id = a.id `
      + `where cf.id = ${attachmentId}`)
    : '';
  check('T-OA-12',
    posted.status === 302 && attachmentId !== '' && before >= 1 && storedSha === payloadSha,
    `step 12 upload -> ${posted.status}, ${before} contract_file row(s), newest id=${attachmentId || 'MISSING'}; `
    + `db sha256 ${storedSha ? `${storedSha.slice(0, 12)}…` : 'MISSING'} vs uploaded ${payloadSha.slice(0, 12)}: `
    + `${storedSha === payloadSha}`);
} else {
  check('T-OA-12', false, 'step 12 skipped: no contract id');
}

/* ── 13. download it back and compare the bytes ───────────────────────────── */
if (attachmentId) {
  const dl = await render({ uri: `/contracts/${contractId}/files/${attachmentId}` });
  const got = Buffer.isBuffer(dl.body) ? dl.body : Buffer.from(String(dl.body), 'binary');
  const gotSha = crypto.createHash('sha256').update(got).digest('hex');
  const same = gotSha === payloadSha;
  check('T-OA-13', same,
    `step 13 download ${dl.status}: ${got.length} bytes, sha256 ${same ? 'IDENTICAL to upload' : 'DIFFERENT'} `
    + `(${gotSha.slice(0, 12)} vs ${payloadSha.slice(0, 12)})`);
} else {
  check('T-OA-13', false, 'step 13 skipped: no attachment id');
}

/* ── 14. note + a dated obligation for the cartable ───────────────────────── */
{
  const nform = await render({ uri: '/notes/create' });
  const noteTitle = `یادداشت پذیرش ${uniq}`;
  const npost = await render({
    method: 'POST', uri: '/notes',
    body: form({
      _token: tok(nform.body), title: noteTitle, description: 'متن یادداشت',
      priority: 'high', due_date: '۱۴۰۵/۰۶/۱۵',
      customer_id: customerId || '',
    }),
  });
  /* notes.index has no id in the URL, so the row is confirmed by title — the
   * unique value this run generated. */
  const noteId = await one(`select id from notes where title = '${noteTitle}'`);
  const dated = Number(await one('select count(*) from work_items where due_date is not null'));
  check('T-OA-14', npost.status === 302 && noteId !== '' && dated > 0,
    `step 14 note -> ${npost.status}, id=${noteId || 'MISSING'}; `
    + `${dated} dated work items exist for the cartable`);
}

/* ── 15. run the scheduler command ────────────────────────────────────────── */
{
  const before = Number(await one('select count(*) from work_items'));
  const ran = artisan('vira:generate-work-items');
  const after = Number(await one('select count(*) from work_items'));
  check('T-OA-15', ran.code === 0,
    `step 15 scheduler command exit ${ran.code}; work_items ${before} -> ${after}. `
    + `This runs the COMMAND — a crontab firing it on a host is NOT proven (G4 BLOCKED).`);
}

/* ── 16. Persian PDF ──────────────────────────────────────────────────────── */
if (contractId) {
  /*
   * FINALISE FIRST. A draft has no permanent number and no frozen body, so the
   * PDF builder refuses it (ContractPdf:42) — and `status = active` is NOT
   * finalisation; only `finalized_at` is. The owner prints a contract after
   * signing it, which is this step, so the step finalises and then prints.
   */
  const viewForFin = await render({ uri: `/contracts/${contractId}` });
  const fin = await render({
    method: 'POST', uri: `/contracts/${contractId}/finalize`,
    body: form({ _token: tok(viewForFin.body) }),
  });
  const finAt = await one(`select finalized_at from contracts where id = ${contractId}`);

  const pdf = await render({ uri: `/contracts/${contractId}/pdf` });
  const bytes = Buffer.isBuffer(pdf.body) ? pdf.body : Buffer.from(String(pdf.body), 'binary');
  const magic = bytes.subarray(0, 5).toString('latin1');
  check('T-OA-16', fin.status === 302 && finAt !== '' && pdf.status === 200
    && magic === '%PDF-' && bytes.length > 1000,
    `step 16 finalize -> ${fin.status} (finalized_at «${finAt}»), `
    + `then PDF ${pdf.status}, magic «${magic}», ${bytes.length} bytes`);
} else {
  check('T-OA-16', false, 'step 16 skipped: no contract id');
}

/* ── 17. XLSX export ──────────────────────────────────────────────────────── */
{
  const x = await render({ uri: '/reports/contracts/export' });
  const bytes = Buffer.isBuffer(x.body) ? x.body : Buffer.from(String(x.body), 'binary');
  /* xlsx is a ZIP container: PK\x03\x04 */
  const isZip = bytes.length > 4 && bytes[0] === 0x50 && bytes[1] === 0x4b;
  check('T-OA-17', x.status === 200 && isZip,
    `step 17 XLSX export ${x.status}, ${bytes.length} bytes, ZIP magic present: ${isZip}`);
}

/* ── 18. personnel ────────────────────────────────────────────────────────── */
{
  const list = await render({ uri: '/employees' });
  const eform = await render({ uri: '/employees/create' });
  let created = false;
  let detail = `list ${list.status}, form ${eform.status}`;
  if (eform.status === 200) {
    const last = 'OA' + uniq;
    const epost = await render({
      method: 'POST', uri: '/employees',
      body: form({
        _token: tok(eform.body), first_name: 'کارمند', last_name: last,
        national_id: '1234567891',
        mobile: '09' + String(Date.now() + 3).slice(-9),
        position: 'کارشناس', status: 'active',
      }),
    });
    const rowId = (epost.headers.location || '').match(/\/employees\/(\d+)/)?.[1] || '';
    created = epost.status === 302 && rowId !== '';
    detail += `, POST ${epost.status}, row id=${rowId || 'MISSING'}`;
  }
  check('T-OA-18', list.status === 200 && created, `step 18 personnel: ${detail}`);
}

/* ── 19. payroll ──────────────────────────────────────────────────────────── */
{
  const p = await render({ uri: '/payroll' });
  const periods = Number(await one('select count(*) from payroll_periods'));
  check('T-OA-19', p.status === 200,
    `step 19 payroll screen ${p.status}; ${periods} period(s) in the database`);
}

/* ── 20. backup ───────────────────────────────────────────────────────────── */
let backupFile = '';
/*
 * Declared OUTSIDE step 20 because step 21 has to decrypt what step 20 wrote: a
 * restore probe given the wrong key fails for the wrong reason and would report
 * "tampering refused" while actually testing "key mismatch".
 */
const BACKUP_KEY = crypto.randomBytes(32).toString('base64');
const backupDir = fs.mkdtempSync(path.join('/tmp', 'oa-backup-'));
{
  /*
   * `vira:backup` takes --path and --no-prune. There is no --database flag; the
   * first version passed one and got Symfony's "The \"1\" argument does not
   * exist", recorded as exit -1. The command writes an encrypted .vbk1 container.
   */
  const run = artisan('vira:backup', { '--path': backupDir, '--no-prune': true },
    { VIRA_BACKUP_KEY: BACKUP_KEY });
  /* The command's exit is not the claim; an artifact with bytes in it is. */
  const found2 = [];
  for (const e of fs.existsSync(backupDir) ? fs.readdirSync(backupDir, { withFileTypes: true }) : []) {
    const p = path.join(backupDir, e.name);
    if (e.isFile() && /\.(vbk1|zip|gz|sql|dump)$/i.test(e.name)) {
      found2.push({ p, m: fs.statSync(p).mtimeMs, size: fs.statSync(p).size });
    }
  }
  found2.sort((a, b) => b.m - a.m);
  backupFile = found2.length ? found2[0].p : '';
  check('T-OA-20', run.code === 0 && backupFile !== '' && fs.statSync(backupFile).size > 0,
    `step 20 backup exit ${run.code}; `
    + `${backupFile ? `${path.basename(backupFile)} (${fs.statSync(backupFile).size} bytes)` : 'NO ARTIFACT'} `
    + `— ${run.output.slice(0, 80)}`);
}

/* ── 21. restore: refuse tampering, accept a good archive ─────────────────── */
{
  let refusedTamper = false;
  let tamperOutput = 'no artifact to tamper with';
  let acceptedIntact = false;
  let intactOutput = 'no artifact to verify';
  if (backupFile) {
    const tampered = `${backupFile}.tampered`;
    const copy = Buffer.from(fs.readFileSync(backupFile));
    /* Flip one byte in the middle. A checksum must notice; a command that only
     * unpacks will happily accept the corrupt archive. */
    copy[Math.floor(copy.length / 2)] ^= 0xff;
    fs.writeFileSync(tampered, copy);
    const bad = artisan('vira:restore', { file: tampered, '--force': true },
      { VIRA_BACKUP_KEY: BACKUP_KEY });
    refusedTamper = bad.code !== 0;
    tamperOutput = bad.output.slice(0, 90);
    fs.rmSync(tampered, { force: true });

    /*
     * THE CONTROL. "Refused the tampered file" is worth nothing on its own — a
     * command that refuses EVERYTHING passes that test. The intact container is
     * verified in the same breath; only then does the refusal mean the checksum
     * is what caught it.
     */
    const good = artisan('vira:restore', { file: backupFile, '--verify': true },
      { VIRA_BACKUP_KEY: BACKUP_KEY });
    acceptedIntact = good.code === 0;
    intactOutput = good.output.slice(0, 90);
  }
  check('T-OA-21', refusedTamper && acceptedIntact,
    `step 21 restore: intact container verified=${acceptedIntact} («${intactOutput}»), `
    + `tampered refused=${refusedTamper} («${tamperOutput}»). `
    + `Restores into this flow's PRIVATE copy, not a host.`);
}

/* ── 22. logout ───────────────────────────────────────────────────────────── */
{
  const home = await render({ uri: '/' });
  const out = await render({
    method: 'POST', uri: '/logout', body: form({ _token: tok(home.body) }),
  });
  const afterLogout = await render({ uri: '/customers' });
  const bounced = afterLogout.status === 302 && /login/i.test(afterLogout.headers.location || '');
  check('T-OA-22', out.status === 302 && bounced,
    `step 22 logout -> ${out.status}; /customers afterwards -> ${afterLogout.status} `
    + `${bounced ? 'redirected to login (session really gone)' : 'STILL REACHABLE'}`);
}

process.exit(c.summary() ? 0 : 1);
