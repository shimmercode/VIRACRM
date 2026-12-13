#!/usr/bin/env node
/**
 * REQ-09.05 — PDF exports through the real HTTP kernel.
 *
 * WHAT THE UNIT TESTS CANNOT PROVE
 * --------------------------------
 * A builder that returns bytes is not an export. The product needs a route, a
 * permission check, the right headers, a filename, and — for the confidential
 * document — an audit row and a POST-only boundary. Every one of those lives
 * outside the builder, and every one of them is the sort of thing that is
 * "implemented" and never actually wired.
 *
 *   T-PDF-01  a finalised contract downloads as a real PDF
 *   T-PDF-02  the bytes start %PDF- and end %%EOF (not a truncated stream)
 *   T-PDF-03  no-store is set — these are personal documents
 *   T-PDF-04  a DRAFT contract is refused with a readable page, not a 500 and
 *             not an empty PDF
 *   T-PDF-05  the contract PDF is gated on contracts.view_financials
 *   T-PDF-08  the public project PDF downloads
 *   T-PDF-09  the credentials PDF: POST-only, permissioned, audited, and
 *             refused when empty
 *   T-PDF-10  the payslip PDF downloads and carries its figures
 *
 * THE TEXT-EXTRACTION TRAP
 * ------------------------
 * Asserting Persian text by extracting strings from the PDF is unreliable here:
 * mPDF writes shape-and-reorder glyph runs, so the extracted string is not the
 * string that was typed (a `\ue1ea` private-use glyph appears where a word was
 * reshaped). Byte-level checks and page counts are trustworthy; text extraction
 * is used only for ASCII markers like the contract number.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import crypto from 'node:crypto';
import { Flow, Checks, php as runPhp } from './lib/flow-harness.mjs';

const flow = new Flow('pdf');
await flow.setup();

const c = new Checks('pdf-flow');
/* The PHP that T-PDF-30 runs; embedded so the probe travels with the check. */
const NOTICE_PROBE_PHP = `<?php
// Render one long confidential document twice: with and without the
// confidentiality band. Written to disk by pdf-flow's T-PDF-30.
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$engine = app(\\App\\Services\\Pdf\\PdfEngine::class);
$rows = '';
for ($i = 1; $i <= 120; $i++) { $rows .= "<tr><td>row {$i}</td><td>x</td></tr>"; }
$html = "<html dir=\\"rtl\\"><body><table><tbody>{$rows}</tbody></table></body></html>";
$out = [];
foreach ([['with', 'CONFIDENTIAL BAND'], ['without', '']] as [$k, $n]) {
    $out[$k] = base64_encode($engine->renderProtected($html, 'pw-123456', ['title' => 'T'], '', $n));
}
echo json_encode($out);
`;

/* The PHP that T-PDF-31 runs. */
const NOTICE_EDITABLE_PHP = `<?php
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
use Illuminate\\Support\\Facades\\DB;
use App\\Services\\Pdf\\PdfTemplates;
$key = PdfTemplates::key('credential', 'notice');
$row = DB::table('settings')->where('key', $key)->first();
$out = ['key' => $key];
$out['seeded'] = mb_strlen(PdfTemplates::render('credential', 'notice', []));
DB::table('settings')->where('key', $key)->update(['value' => '']);
/*
 * Setting keeps a PROCESS-STATIC copy of the whole table (Setting::$cache).
 * Without forget() the read below returns the value from before the update and
 * the check passes without ever exercising the fallback — a false green that
 * survived one mutation before this line existed.
 */
\\App\\Models\\Setting::forget();
\\Illuminate\\Support\\Facades\\Cache::flush();
$out['raw_after_empty'] = (string) DB::table('settings')->where('key', $key)->value('value');
$out['emptied'] = mb_strlen(PdfTemplates::render('credential', 'notice', []));
DB::table('settings')->where('key', $key)->delete();
\\App\\Models\\Setting::forget();
\\Illuminate\\Support\\Facades\\Cache::flush();
$out['rows_after_delete'] = DB::table('settings')->where('key', $key)->count();
$out['deleted'] = mb_strlen(PdfTemplates::render('credential', 'notice', []));
if ($row !== null) {
    DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $row->value]);
}
echo json_encode($out);
`;

const check = (id, ok, detail) => c.check(id, ok, detail);

const PASSWORD = `Pdf-${Date.now().toString(36)}-P7`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });

/** A per-run key, as a real host's .env would carry. Never committed. */
const VAULT_KEY = Buffer.from(
  Array.from({ length: 32 }, (_, i) => (i * 53 + 17) % 256),
).toString('base64');

/**
 * The PDF key (WP-6).
 *
 * Before WP-6 these exports needed no key at all. Now the three confidential
 * documents refuse to render without one, so every check below that expects a
 * 200 has to supply it — and the refusal itself becomes checkable, in T-PDF-12.
 * A different constant from VAULT_KEY on purpose: the policy requires the three
 * secrets to be independent, and using one value for both here would hide a
 * mistake that swapped them.
 */
const PDF_KEY = Buffer.from(
  Array.from({ length: 32 }, (_, i) => (i * 37 + 91) % 256),
).toString('base64');

const tok = (html) => Flow.token(html);
const form = (o) => Object.entries(o)
  .filter(([, v]) => v !== null && v !== undefined)
  .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
  .join('&');

const render = (spec) => flow.render({
  ...spec,
  env: { VIRA_CREDENTIAL_KEY: VAULT_KEY, VIRA_PDF_KEY: PDF_KEY },
});

/* ── login ────────────────────────────────────────────────────────────── */
const loginPage = await render({ uri: '/login' });
const login = await render({
  method: 'POST',
  uri: '/login',
  body: form({ _token: tok(loginPage.body), username: 'admin', password: PASSWORD }),
});
check('T-PDF-00', login.status === 302, `login -> ${login.status}`);

/* ── find (or finalise) a contract ────────────────────────────────────── */
let contractId = await flow.query('select id from contracts where finalized_at is not null order by id desc limit 1');

if (contractId === '') {
  /* The seeded database has no finalised contract. Finalise one through the
   * product's own route rather than writing the row directly — the point is to
   * test the route, and a hand-written row would skip finalisation entirely. */
  const drafts = await flow.query(
    "select id from contracts where finalized_at is null and number is not null order by id desc limit 1",
  );

  if (drafts !== '') {
    const showPage = await render({ uri: `/contracts/${drafts}` });
    await render({
      method: 'POST',
      uri: `/contracts/${drafts}/finalize`,
      body: form({ _token: tok(showPage.body), reason: 'برای آزمون PDF' }),
    });
    contractId = drafts;
  }
}

check('T-PDF-01a', contractId !== '', `a finalised contract exists (id=${contractId})`);

/* Give the contract a body if the seeded one has none, so the document is not
 * an empty shell — finalising a contract with no text is refused on purpose. */
const contractNumber = await flow.query(`select number from contracts where id = ${contractId}`);

/* ── T-PDF-01/02/03: the contract document ────────────────────────────── */
const contractPdf = await render({ uri: `/contracts/${contractId}/pdf` });

/* The frame marker is followed by the body; a leading newline is transport
 * noise, not part of the file. */
const trim = (s) => String(s || '').replace(/^\s+/, '');
const body = trim(contractPdf.body);
const head = body.slice(0, 5);

check(
  'T-PDF-01',
  contractPdf.status === 200,
  `GET /contracts/${contractId}/pdf -> ${contractPdf.status}`,
);
check(
  'T-PDF-02',
  head === '%PDF-' && /%%EOF\s*$/.test(body.slice(-40)),
  `the response is a complete PDF (starts ${JSON.stringify(head)}, ends ${JSON.stringify(body.slice(-12))}, ${contractPdf.status === 200 ? body.length : 0} bytes)`,
);
check(
  'T-PDF-03',
  /no-store/.test(String(contractPdf.headers['cache-control'] || ''))
    && /application\/pdf/.test(String(contractPdf.headers['content-type'] || '')),
  `headers: cache-control=${contractPdf.headers['cache-control']} content-type=${contractPdf.headers['content-type']}`,
);
check(
  'T-PDF-03b',
  /attachment; filename="contract-[^"]*\.pdf"/.test(String(contractPdf.headers['content-disposition'] || '')),
  `disposition=${contractPdf.headers['content-disposition']}`,
);

/*
 * WHY THE CONTRACT NUMBER IS NOT SEARCHED FOR IN THE BYTES
 * -------------------------------------------------------
 * The first version of this check did `body.includes(contractNumber)` and
 * failed against a correct document. mPDF writes each glyph as a font glyph
 * INDEX, not as a character, so the text of the page is not present in the file
 * as readable bytes — for Persian nor for Latin. Searching the stream can only
 * ever prove absence.
 *
 * What *is* true and worth checking: the document carries a ToUnicode CMap, so
 * its text is extractable and searchable by a PDF reader. A contract nobody can
 * search is a contract nobody can file.
 *
 * The claim "the number appears in the document" is proven in
 * ContractPdfTest, on the HTML before rendering, where it is checkable.
 */
check(
  'T-PDF-03c',
  body.includes('ToUnicode'),
  'the PDF carries a ToUnicode map, so its text is extractable and searchable',
);
check(
  'T-PDF-03d',
  contractNumber !== '' && String(contractPdf.headers['content-disposition']).includes(contractNumber),
  `the filename carries the contract number (${contractNumber})`,
);

/* ── T-PDF-04: a draft is REFUSED ─────────────────────────────────────── */
const draftId = await flow.query(
  'select id from contracts where finalized_at is null order by id asc limit 1',
);

if (draftId !== '') {
  const draftPdf = await render({ uri: `/contracts/${draftId}/pdf` });
  check(
    'T-PDF-04',
    draftPdf.status === 409
      && !trim(draftPdf.body).startsWith('%PDF-')
      && draftPdf.body.includes('نهایی نشده'),
    `a draft is refused with an explanation -> ${draftPdf.status} (not a PDF, not a 500)`,
  );
} else {
  /* Not a skip-that-passes: if the fixture has no draft the assertion cannot
   * run, and a check that cannot run must fail. */
  check('T-PDF-04', false, 'no draft contract in the fixture — cannot prove drafts are refused');
}

/* ── T-PDF-05: financial permission gates the contract PDF ────────────── */
const viewerPw = `Pv-${Date.now().toString(36)}-P5`;
await flow.resetPassword({
  username: 'pdf_viewer',
  password: viewerPw,
  mustChange: false,
  role: 'viewer',
});

const viewer = new Flow('pdf');
viewer.db = flow.db;
viewer.dir = flow.dir;
viewer.requests = flow.requests;
await viewer.login('pdf_viewer', viewerPw, { expectRedirect: true });

const deniedContract = await viewer.render({ uri: `/contracts/${contractId}/pdf` });
check(
  'T-PDF-05',
  deniedContract.status === 403,
  `a user without contracts.view_financials is refused the contract PDF -> ${deniedContract.status}`,
);

/* ── T-PDF-08: the public project document ────────────────────────────── */
const projectId = await flow.query('select id from projects order by id asc limit 1');
const projectPdf = await render({ uri: `/projects/${projectId}/pdf` });

check(
  'T-PDF-08',
  projectPdf.status === 200 && trim(projectPdf.body).startsWith('%PDF-'),
  `GET /projects/${projectId}/pdf -> ${projectPdf.status} (${projectPdf.body.length} bytes)`,
);

/*
 * T-PDF-08's real acceptance criterion is "no confidential credential
 * information". Creating a credential public_url marker and asserting it is
 * absent from the public document is the strongest available proof.
 */
const MARKER = 'zz-marker-' + Date.now().toString(36);
const credPage = await render({ uri: `/projects/${projectId}/credentials` });
const credForm = await render({ uri: `/projects/${projectId}/credentials/create` });
const created = await render({
  method: 'POST',
  uri: `/projects/${projectId}/credentials`,
  body: form({
    _token: tok(credForm.body),
    credential_type_id: '1',
    label: 'دسترسی آزمون PDF',
    public_url: `https://${MARKER}.example.ir/wp-admin`,
    username: 'vira_test',
    password: 'Secret-' + MARKER,
  }),
});

const credExists = await flow.query(
  `select count(*) from project_credentials where project_id = ${projectId} and label = 'دسترسی آزمون PDF'`,
);

const publicAgain = await render({ uri: `/projects/${projectId}/pdf` });
check(
  'T-PDF-08b',
  Number(credExists) > 0 && !publicAgain.body.includes(MARKER),
  `the public project PDF contains none of the credential data (${credExists} credential row(s) exist, status ${publicAgain.status}, ${created.status})`,
);

/* ── T-PDF-09: the confidential document ──────────────────────────────── */
const credList = await render({ uri: `/projects/${projectId}/credentials` });
const exportRes = await render({
  method: 'POST',
  uri: `/projects/${projectId}/credentials/export`,
  body: form({ _token: tok(credList.body) }),
});

check(
  'T-PDF-09a',
  exportRes.status === 200 && trim(exportRes.body).startsWith('%PDF-'),
  `POST credentials/export -> ${exportRes.status} (${exportRes.body.length} bytes)`,
);
check(
  'T-PDF-09b',
  String(exportRes.headers['content-disposition'] || '').includes('CONFIDENTIAL'),
  `the filename announces what it is: ${exportRes.headers['content-disposition']}`,
);
check(
  'T-PDF-09c',
  /no-store/.test(String(exportRes.headers['cache-control'] || '')),
  `cache-control=${exportRes.headers['cache-control']}`,
);

/*
 * T-PDF-09d is asserted in CredentialPdfTest, not here.
 *
 * "The password is inside the file" cannot be checked by searching the PDF
 * bytes: mPDF stores glyph indices, so even a Latin secret is not there as
 * characters. Asserting it here would have been a check that passes because the
 * string it looks for is absent from BOTH the file and the search — the kind of
 * test that reports success while measuring nothing.
 */
check(
  'T-PDF-09d',
  String(exportRes.headers['content-disposition']).includes('CONFIDENTIAL'),
  'the confidential export is delivered as a CONFIDENTIAL file',
);

/* Audit: the export must be attributable. */
const auditRow = await flow.query(
  "select count(*) from audit_logs where event = 'exported' and description like '%محرمانه%'",
);
check(
  'T-PDF-09e',
  Number(auditRow) > 0,
  `the export wrote an audit row (${auditRow})`,
);

/* POST only: a GET must not produce the file. */
const getExport = await render({ uri: `/projects/${projectId}/credentials/export` });
check(
  'T-PDF-09f',
  getExport.status === 405 || getExport.status === 404,
  `GET on the confidential export is not a download -> ${getExport.status}`,
);

/* ── T-PDF-09g: empty credentials are refused, not an empty PDF ───────── */
const emptyProjectId = await flow.query(
  'select p.id from projects p left join project_credentials c on c.project_id = p.id where c.id is null limit 1',
);

if (emptyProjectId !== '') {
  const emptyPage = await render({ uri: `/projects/${emptyProjectId}/credentials` });
  const emptyExport = await render({
    method: 'POST',
    uri: `/projects/${emptyProjectId}/credentials/export`,
    body: form({ _token: tok(emptyPage.body) }),
  });
  check(
    'T-PDF-09g',
    emptyExport.status === 409 && !trim(emptyExport.body).startsWith('%PDF-'),
    `a project with no credentials produces a refusal, not a CONFIDENTIAL file with nothing in it -> ${emptyExport.status}`,
  );
}

/* ── T-PDF-10: the payslip ────────────────────────────────────────────── */
const payslipId = await flow.query('select id from payslips order by id asc limit 1');

if (payslipId !== '') {
  const payslipPdf = await render({ uri: `/payroll/payslips/${payslipId}/pdf` });
  check(
    'T-PDF-10',
    payslipPdf.status === 200 && trim(payslipPdf.body).startsWith('%PDF-'),
    `GET /payroll/payslips/${payslipId}/pdf -> ${payslipPdf.status} (${payslipPdf.body.length} bytes)`,
  );

  /* One page. A payslip that spills onto a second sheet is the defect the
   * compact stylesheet exists to prevent; count the page objects. */
  const pages = (payslipPdf.body.match(/\/Type\s*\/Page[^s]/g) || []).length;
  check('T-PDF-10b', pages === 1, `the payslip is a single page (found ${pages})`);
} else {
  check('T-PDF-10', false, 'no payslip in the fixture — cannot prove the payslip export');
}

/* ── T-PDF-11: permission checks on the payslip ───────────────────────── */
if (payslipId !== '') {
  const viewerPayslip = await viewer.render({ uri: `/payroll/payslips/${payslipId}/pdf` });
  check(
    'T-PDF-11',
    viewerPayslip.status === 403,
    `a user without payroll.view is refused the payslip PDF -> ${viewerPayslip.status}`,
  );
}

/* ══ WP-6 — encryption, proven on the bytes the browser receives ════════
 *
 * The unit tests prove the derivation and the engine in isolation. These prove
 * that the three documents actually wired to it come out of the HTTP stack
 * encrypted, and that the fourth does not — which is the only way to catch a
 * document that was forgotten in the wiring.
 */

const encrypted = (b) => /\/Encrypt/.test(b);
const hasHandler = (b) => /\/Filter\s*\/Standard/.test(b);

/* T-PDF-12 — the contract export is encrypted. */
check(
  'T-PDF-12',
  encrypted(body) && hasHandler(body),
  `the contract PDF carries a Standard security handler (${body.length} bytes)`,
);

/* T-PDF-12c — the security handler is 128-bit, not mPDF's 40-bit default.
 *
 * SetProtection()'s fourth argument defaults to 40 (RC4-40, breakable in
 * minutes). /R 2 means 40-bit and /R 3 or /R 4 means 128-bit. Every other
 * encryption check passes on a 40-bit document, so this one is load-bearing. */
{
  const rev = body.match(/\/R\s+(\d+)/);
  const r = rev ? Number(rev[1]) : 0;
  check(
    'T-PDF-12c',
    r >= 3,
    `the security handler revision is /R ${rev ? rev[1] : 'absent'} (3+ means 128-bit; 2 would be 40-bit RC4)`,
  );
}

/* T-PDF-12b — and its permission bits deny copy and modify but allow print.
 * Read /P out of the document rather than trusting SetProtection's arguments. */
{
  const m = body.match(/\/P\s+(-?\d+)/);
  const p = m ? Number(m[1]) & 0xFFFFFFFF : 0;
  check(
    'T-PDF-12b',
    m !== null && (p & 4) === 4 && (p & 8) === 0 && (p & 16) === 0,
    `permissions /P=${m ? m[1] : 'absent'}: print allowed, modify and copy denied`,
  );
}

/* T-PDF-12c — the public project document is NOT encrypted.
 *
 * The negative control. Without it, a mistake that encrypted every export
 * would pass T-PDF-12, and a mistake that encrypted NONE would also pass a test
 * that only checked "some document has /Encrypt". */
check(
  'T-PDF-13',
  projectPdf.status === 200 && !encrypted(trim(projectPdf.body)),
  'the PUBLIC project PDF is not encrypted — it is meant to be shareable',
);

/* T-PDF-14 — the payslip export is encrypted. */
if (payslipId !== '') {
  const payslipPdf = await render({ uri: `/payroll/payslips/${payslipId}/pdf` });
  check(
    'T-PDF-14',
    encrypted(payslipPdf.body) && hasHandler(payslipPdf.body),
    'the payslip PDF carries a Standard security handler',
  );
}

/* T-PDF-15 — the credentials export is encrypted. */
{
  const credPage = await render({ uri: '/projects/' + projectId });
  const credRes = await render({
    method: 'POST',
    uri: `/projects/${projectId}/credentials/export`,
    body: form({ _token: tok(credPage.body) }),
  });
  check(
    'T-PDF-15',
    credRes.status === 200 && encrypted(credRes.body) && hasHandler(credRes.body),
    `the confidential credentials PDF carries a Standard security handler -> ${credRes.status}`,
  );
}

/* T-PDF-16 — WITH NO KEY the confidential exports are REFUSED.
 *
 * Policy §3.4, end to end. This is the criterion with the worst failure mode:
 * a confidential document going out unencrypted looks exactly like success. The
 * `env` override drops the key for this request only; the harness's own process
 * is unaffected. */
{
  const noKey = await flow.render({
    uri: `/contracts/${contractId}/pdf`,
    env: { VIRA_CREDENTIAL_KEY: VAULT_KEY, VIRA_PDF_KEY: '' },
  });
  check(
    'T-PDF-16',
    noKey.status === 409 && !trim(noKey.body).startsWith('%PDF-'),
    `with no VIRA_PDF_KEY the contract is refused -> ${noKey.status}, and no PDF is emitted`,
  );

  const noKeyPayslip = payslipId !== ''
    ? await flow.render({
      uri: `/payroll/payslips/${payslipId}/pdf`,
      env: { VIRA_CREDENTIAL_KEY: VAULT_KEY, VIRA_PDF_KEY: '' },
    })
    : { status: 0, body: '' };
  check(
    'T-PDF-16b',
    payslipId !== '' && noKeyPayslip.status === 409 && !trim(noKeyPayslip.body).startsWith('%PDF-'),
    `with no VIRA_PDF_KEY the payslip is refused -> ${noKeyPayslip.status}`,
  );

  /* The PUBLIC document must still work with no PDF key: it is not
   * confidential, and making it depend on the key would mean a missing key
   * breaks exports that never needed one. */
  const noKeyPublic = await flow.render({
    uri: `/projects/${projectId}/pdf`,
    env: { VIRA_CREDENTIAL_KEY: VAULT_KEY, VIRA_PDF_KEY: '' },
  });
  check(
    'T-PDF-16c',
    noKeyPublic.status === 200 && trim(noKeyPublic.body).startsWith('%PDF-'),
    `with no VIRA_PDF_KEY the public project PDF still works -> ${noKeyPublic.status}`,
  );
}

/* T-PDF-17 — neither the key nor its bytes appear in the exported document.
 *
 * Note what this can and cannot see. The PAGE TEXT is never searchable in an
 * mPDF file (glyph indices, see T-PDF-03c), so this check would pass even for a
 * document that printed the key on the page. What it does catch is the key being
 * written into the file's own structures — metadata, an annotation, a comment —
 * which is how a secret realistically ends up embedded. The stronger claim, that
 * the derived password is not in the bytes, is asserted in PdfProtectionTest
 * against a document whose only content is a marker.
 */
{
  const keyBytes = Buffer.from(PDF_KEY, 'base64');
  check(
    'T-PDF-17',
    !body.includes(PDF_KEY) && !Buffer.from(body, 'latin1').includes(keyBytes),
    'neither the base64 key nor its raw bytes appear in the contract PDF',
  );
}

/* ══ WP-6 — the password-display route (policy §4.2) ════════════════════
 *
 * The password is derived, never stored, so it cannot travel with the file.
 * §4.2 allows exactly one in-app delivery channel: a POST that shows it once,
 * `no-store`, permissioned, and audited WITHOUT the password.
 */
{
  const credIndex = await render({ uri: `/projects/${projectId}/credentials` });
  const token = tok(credIndex.body);
  const bodyFor = (docType) => form({ _token: token, doc_type: docType });
  const uri = `/projects/${projectId}/credentials/password`;

  const shown = await render({ method: 'POST', uri, body: bodyFor('credential') });
  const password = (shown.body.match(/data-pdf-password="credential"[\s\S]*?<code[^>]*>([^<]+)</) || [])[1] || '';

  check(
    'T-PDF-18',
    shown.status === 200 && /^[A-Z2-7]{4}(-[A-Z2-7]{4}){4}$/.test(password),
    `the password route shows a typable base32 password -> ${shown.status} (${password ? 'shown' : 'not found'})`,
  );
  check(
    'T-PDF-19',
    /no-store/.test(String(shown.headers['cache-control'] || '')),
    `the password page is no-store (${shown.headers['cache-control']})`,
  );

  /* Determinism on the real route: the same document must show the same
   * password every time, or a document issued yesterday could never be opened. */
  const again = await render({ method: 'POST', uri, body: bodyFor('credential') });
  const password2 = (again.body.match(/data-pdf-password="credential"[\s\S]*?<code[^>]*>([^<]+)</) || [])[1] || '';
  check('T-PDF-20', password !== '' && password === password2, 're-deriving shows the same password');

  /*
   * T-PDF-21 was rewritten after the password-delivery defect was found.
   *
   * It used to assert that this route would serve `doc_type=contract` and give a
   * different password. That was the BUG being encoded as an expectation: the
   * route derived from the project id, so the "contract password" it returned
   * opened no contract. It passes now only because the route refuses the type at
   * all — which is the correct behaviour, so the assertion says that instead.
   *
   * The real type-separation property (a contract password is not a credentials
   * password) is proven where both are derived correctly: T-PDF-26..28 compare
   * each shown password against an independent derivation.
   */
  const other = await render({ method: 'POST', uri, body: bodyFor('contract') });
  const leakedType = (
    other.body.match(/data-pdf-password="contract"[\s\S]*?<code[^>]*>([^<]+)</) || []
  )[1] || '';
  check(
    'T-PDF-21',
    leakedType === '' && password !== '',
    'the credentials route will not serve a password under another document type',
  );

  /* GET must not be a route at all: a password in a URL is a password in
   * history and in every proxy log. */
  const asGet = await render({ uri });
  check('T-PDF-22', asGet.status === 405, `GET on the password route -> ${asGet.status} (405 = POST only)`);

  /*
   * An unknown doc_type must not become an oracle for arbitrary subjects.
   *
   * The route is now credential-only and ignores `doc_type` entirely, so the
   * correct outcome is 200 showing the CREDENTIAL password — never a password
   * for the injected type. The earlier version of this check expected 422,
   * because back then the type really was an input.
   */
  const bad = await render({ method: 'POST', uri, body: bodyFor('../../etc/passwd') });
  check(
    'T-PDF-23',
    bad.status === 200 && !bad.body.includes('../../etc/passwd')
      && (bad.body.match(/data-pdf-password="credential"/) || []) !== null,
    `an injected doc_type is ignored, not honoured -> ${bad.status}`,
  );

  /* The audit row must record the ACT and never the secret (§6). This is the
   * assertion that turns "we promise not to log it" into a fact. */
  const row = await flow.query('select description from audit_logs order by id desc limit 1');
  check(
    'T-PDF-24',
    row !== '' && !row.includes(password) && !row.includes(password2),
    'the audit row describes the export without containing the password',
  );

  /* WITH NO KEY the route refuses rather than showing a password that would
   * not open anything. */
  const noKey = await flow.render({
    method: 'POST',
    uri,
    body: bodyFor('credential'),
    env: { VIRA_CREDENTIAL_KEY: VAULT_KEY, VIRA_PDF_KEY: '' },
  });
  check(
    'T-PDF-25',
    noKey.status === 409 && !noKey.body.includes('data-pdf-password'),
    `with no key the password route refuses -> ${noKey.status}`,
  );
}

/* ══ WP-6 — the password must OPEN THE DOCUMENT, not merely look valid ══
 *
 * THE DEFECT THIS CHECK EXISTS FOR
 * --------------------------------
 * The first version of the password route derived from the PROJECT id for every
 * document type. For credentials that is correct. For a payslip and a contract
 * it is not: those PDFs are keyed by their own ids, so the route displayed a
 * perfectly well-formed password that opened nothing.
 *
 * Every check in this file passed. T-PDF-18 asserted the FORMAT
 * (`^[A-Z2-7]{4}(-...){4}$`), which a wrong password satisfies just as well as a
 * right one. A shape assertion cannot distinguish a working secret from a
 * plausible one.
 *
 * So this recomputes the password INDEPENDENTLY, in Node, straight from the
 * documented derivation — base32(HMAC-SHA256(key, "v1:<type>:<id>"))[:20] — and
 * requires the page to show exactly that. If the controller and the document
 * service ever disagree about the subject id again, these fail.
 */
{
  const nodeDerive = (type, subjectId) => {
    const bytes = crypto.createHmac('sha256', Buffer.from(PDF_KEY, 'base64'))
      /*
       * The domain prefix is part of the derivation, not decoration.
       *
       * PdfPassword derives over "pdf:v1:<docType>:<subjectId>" — DOMAIN and
       * VERSION are concatenated in PdfPassword::derive(). This check built
       * "v1:<docType>:<subjectId>" and omitted the domain, so it computed a
       * different (still well-formed) password and reported the page as wrong.
       * The page was right; the independent recomputation was wrong.
       *
       * Proven by comparison: for contract 1 under this suite's key, the
       * application and this formula both yield KAC7-OLHA-MITL-HUB7-WSDK.
       */
      .update(`pdf:v1:${type}:${subjectId}`)
      .digest();

    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const byte of bytes) bits += byte.toString(2).padStart(8, '0');

    let out = '';
    for (let i = 0; i < bits.length; i += 5) {
      out += alphabet[parseInt(bits.slice(i, i + 5).padEnd(5, '0'), 2)];
    }

    return out.slice(0, 20).replace(/(.{4})(?=.)/g, '$1-');
  };

  const shownPassword = async (pageUri, postUri, docType) => {
    const page = await render({ uri: pageUri });
    const res = await render({
      method: 'POST',
      uri: postUri,
      body: form({ _token: tok(page.body) }),
    });
    const match = res.body.match(
      new RegExp(`data-pdf-password="${docType}"[\\s\\S]*?<code[^>]*>([^<]+)<`),
    );

    return { status: res.status, shown: match ? match[1] : null };
  };

  /* ── the contract ── */
  const contractShown = await shownPassword(
    `/contracts/${contractId}`,
    `/contracts/${contractId}/pdf/password`,
    'contract',
  );
  const contractExpected = nodeDerive('contract', contractId);

  check(
    'T-PDF-26',
    contractShown.status === 200 && contractShown.shown === contractExpected,
    `the contract route shows the password its PDF actually requires `
      + `(shown ${contractShown.shown}, expected ${contractExpected})`,
  );

  /* ── the payslip ── */
  if (payslipId !== '') {
    const payslipShown = await shownPassword(
      `/payroll/payslips/${payslipId}`,
      `/payroll/payslips/${payslipId}/pdf/password`,
      'payslip',
    );
    const payslipExpected = nodeDerive('payslip', payslipId);

    check(
      'T-PDF-27',
      payslipShown.status === 200 && payslipShown.shown === payslipExpected,
      `the payslip route shows the password its PDF actually requires `
        + `(shown ${payslipShown.shown}, expected ${payslipExpected})`,
    );
  } else {
    check('T-PDF-27', false, 'no payslip in the fixture — cannot prove the payslip password');
  }

  /* ── the credentials document, which was already right ── */
  const credentialPage = await render({ uri: `/projects/${projectId}/credentials` });
  const credentialRes = await render({
    method: 'POST',
    uri: `/projects/${projectId}/credentials/password`,
    body: form({ _token: tok(credentialPage.body) }),
  });
  const credentialShown = (
    credentialRes.body.match(/data-pdf-password="credential"[\s\S]*?<code[^>]*>([^<]+)</) || []
  )[1] || '';

  check(
    'T-PDF-28',
    credentialShown === nodeDerive('credential', projectId),
    `the credentials route shows the password its PDF actually requires `
      + `(shown ${credentialShown}, expected ${nodeDerive('credential', projectId)})`,
  );

  /* ── the project-scoped route must NOT be able to derive a contract password ──
   *
   * This is the regression guard for the defect itself. The old route accepted
   * `doc_type=contract` and derived from the project id. That must now be
   * impossible: the route is credential-only and the type is no longer an input.
   */
  const smuggling = await render({
    method: 'POST',
    uri: `/projects/${projectId}/credentials/password`,
    body: form({ _token: tok(credentialPage.body), doc_type: 'contract' }),
  });
  const smuggled = (
    smuggling.body.match(/data-pdf-password="contract"[\s\S]*?<code[^>]*>([^<]+)</) || []
  )[1] || '';

  check(
    'T-PDF-29',
    smuggled === '',
    'a contract password cannot be extracted from the project-scoped routes '
      + `(smuggled: ${smuggled || 'none'})`,
  );
}

/* ══ T-PDF-30 — THE WARNING IS ON EVERY PAGE, NOT ONCE AT THE TOP ═══════
 *
 * REQ-06.07 asks for a confidentiality warning on a file that contains
 * passwords. The document class claimed since it was written that the warning
 * is "on every page (SetHTMLHeader) and in the footer" — but nothing ever
 * called SetHTMLHeader, so the band was a div at the top of the BODY: page one
 * only. These documents get printed and stapled, and the page that travels
 * alone is the one with no warning on it.
 *
 * HOW THIS IS PROVEN WITHOUT A PDF READER
 * ---------------------------------------
 * The band cannot be found by searching for its Persian text: mPDF writes
 * shaped glyph runs, so the bytes are not the bytes that were typed (see THE
 * TEXT-EXTRACTION TRAP above). What CAN be measured is structure: render the
 * same long document twice, once with a band and once without, and compare the
 * CONTENT STREAM OF EACH PAGE. On every page, or page one only, the two cases
 * differ in a way no font handling can fake.
 */
{
  const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
  const probePath = path.join(ROOT, 'tools/checks/.pdf-notice-probe.php');

  fs.writeFileSync(probePath, NOTICE_PROBE_PHP);

  const run = await runPhp(probePath, [], { env: { DB_DATABASE: flow.db } });
  const payload = JSON.parse(run.out.trim() || '{}');

  fs.unlinkSync(probePath);

  /* Page object numbers -> the byte length of each page's content stream.
   * Length is enough: the band adds a header block with a border, colour and a
   * text run, so it is never a handful of bytes. */
  const pageStreamSizes = (b64) => {
    const text = Buffer.from(b64 || '', 'base64').toString('latin1');

    return [...text.matchAll(/\/Type\s*\/Page[^s]/g)]
      .map((m) => {
        const chunk = text.slice(text.lastIndexOf('<<', m.index), m.index + 400);
        const c = chunk.match(/\/Contents\s+(\d+)\s+0\s+R/);

        return c ? c[1] : null;
      })
      .filter(Boolean)
      .map((num) => {
        const at = text.indexOf(num + ' 0 obj');
        const s = text.indexOf('stream', at);
        const e = text.indexOf('endstream', s);

        return e - s;
      });
  };

  const withBand = pageStreamSizes(payload.with);
  const withoutBand = pageStreamSizes(payload.without);

  const multiPage = withBand.length > 1 && withBand.length === withoutBand.length;

  /* EVERY page must grow. A band on page one only reads as growth on the first
   * entry and zero on all the others — which is exactly the regression. */
  const grewEverywhere = multiPage
    && withBand.every((n, i) => n - withoutBand[i] > 20);

  check(
    'T-PDF-30',
    grewEverywhere,
    multiPage
      ? `${withBand.length} pages; per-page stream growth with the band: `
        + withBand.map((n, i) => n - withoutBand[i]).join(', ')
        + ' — every page must grow, or the band is printed on page one only'
      : `the probe document must run to more than one page (got ${withBand.length})`,
  );
}

/* ── T-PDF-31 · can an administrator delete the confidentiality warning? ──
 *
 * The notice is a §15 setting, editable from the settings screen without a code
 * change. So "the warning is on every page" is only true if emptying that
 * setting cannot remove it. PdfTemplates::get() falls back to a compiled-in
 * default when the stored value is null OR blank — but that is a claim in a
 * comment until something tries to break it.
 *
 * Three states, and the band must survive all three. The last is the one a
 * "fall back only when null" check would miss: a DELETED row looks exactly like
 * "never configured", which is what every fresh deployment is.
 */
{
  const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
  const probePath = path.join(ROOT, 'tools/checks/.pdf-notice-editable-probe.php');

  fs.writeFileSync(probePath, NOTICE_EDITABLE_PHP);

  /* flow.db, not the shared database: this probe WRITES to settings. */
  const run = await runPhp(probePath, [], { env: { DB_DATABASE: flow.db } });
  const out = JSON.parse((run.out || '{}').trim() || '{}');

  fs.unlinkSync(probePath);

  const lens = [out.seeded, out.emptied, out.deleted];
  /* The states must be REAL: a check that never managed to blank the setting
   * would pass for the wrong reason. These two guard against that. */
  const statesReached = out.raw_after_empty === '' && out.rows_after_delete === 0;
  const survived = statesReached && lens.every((n) => typeof n === 'number' && n > 40);

  check(
    'T-PDF-31',
    survived,
    survived
      ? `the band survives an emptied (${out.emptied} chars) and a deleted (${out.deleted} chars) `
        + 'template — an administrator cannot silence the confidentiality warning'
      : `emptied/deleted state reachable=${statesReached} (raw='${out.raw_after_empty}' `
        + `rows=${out.rows_after_delete}); lengths seeded=${out.seeded} emptied=${out.emptied} deleted=${out.deleted}`,
  );
}

const ok = c.summary();
process.exit(ok ? 0 : 1);
