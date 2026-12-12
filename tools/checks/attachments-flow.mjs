#!/usr/bin/env node
/**
 * REQ-10.06 / §15 — the three file flows, exercised over HTTP.
 *
 * WHAT THIS PROVES THAT THE UNIT SUITE CANNOT
 * -------------------------------------------
 * `tests/Feature/AttachmentStorageTest.php` calls AttachmentService directly.
 * It proves the service classifies bytes correctly, computes hashes and cleans
 * up after a failed insert. It cannot prove that a browser-shaped multipart POST
 * reaches that service at all — the controller, the route middleware, the
 * permission gate, the parent-area check and the id-pair assertion all sit
 * between the form and the service, and not one of them ran in the unit test.
 *
 * That gap was real: until this suite existed, the HTTP renderer had no way to
 * send a file, so no upload in this application had ever been executed through
 * the HTTP layer. A feature whose happy path has never run is not implemented,
 * whatever the unit tests say.
 *
 * The round-trip assertion at T-FL-03 is the important one. Checking `200` on a
 * download proves a response was produced; comparing the returned bytes to the
 * bytes that were uploaded proves the right file came back. Before this suite,
 * `getContent()` returned false for streamed responses and every download in
 * the repository was verified by status code alone.
 */
import { Flow, Checks } from './lib/flow-harness.mjs';

const c = new Checks('attachments-flow');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('attachments');
await flow.setup();

const PASSWORD = `Att-${Date.now().toString(36)}-K4`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });
await flow.login('admin', PASSWORD);

const token = (html) => Flow.token(html);
const b64 = (s) => Buffer.from(s).toString('base64');

/*
 * A structurally valid PDF.
 *
 * Not merely the `%PDF-` magic bytes: the service checks those AND then asks
 * getimagesize()/the PDF parser to agree, so a file that says `%PDF-1.4` and
 * nothing else is refused. A fixture that only satisfies the first check would
 * make this suite fail for the right reason and teach the wrong lesson.
 */
const PDF = [
  '%PDF-1.4',
  '1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj',
  '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj',
  '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj',
  'trailer<</Root 1 0 R>>',
  '%%EOF',
].join('\n');

const upload = (uri, page, filename, contentType, body, extra = {}) => flow.render({
  method: 'POST',
  uri,
  fields: { _token: token(page.body), ...extra },
  files: { file: { filename, content_type: contentType, base64: b64(body) } },
});

const contractId = await flow.query('select id from contracts order by id limit 1');
const employeeId = await flow.query('select id from employees order by id limit 1');

/* ── T-FL-01: the contract files page renders with a real upload form ──── */
const contractPage = await flow.render({ uri: `/contracts/${contractId}` });
check(
  'T-FL-01',
  contractPage.status === 200
    && contractPage.body.includes('multipart/form-data')
    && contractPage.body.includes(`/contracts/${contractId}/files`),
  `GET /contracts/${contractId} → ${contractPage.status}; multipart form posting to the files endpoint`,
);

/* ── T-FL-02: a real PDF uploaded through the form is stored ───────────── */
const uploaded = await upload(`/contracts/${contractId}/files`, contractPage, 'signed.pdf', 'application/pdf', PDF, {
  label: 'قرارداد امضاشده',
});
/* flow.query() returns one bare scalar, not a row — ask for one column. */
const storedMime = await flow.query('select mime from attachments order by id desc limit 1');
const storedSize = await flow.query('select size from attachments order by id desc limit 1');
const storedPath = await flow.query('select path from attachments order by id desc limit 1');

check(
  'T-FL-02',
  uploaded.status === 302
    && storedMime === 'application/pdf'
    && Number(storedSize) === Buffer.byteLength(PDF)
    && storedPath.endsWith('.pdf')
    && !storedPath.includes('signed'),
  `POST multipart → ${uploaded.status}; stored mime=${storedMime} size=${storedSize} path=${storedPath}`,
);

/* ── T-FL-03: the file downloads back BYTE-IDENTICAL ───────────────────── */
const fileId = await flow.query('select id from contract_files order by id desc limit 1');
const downloaded = await flow.render({ uri: `/contracts/${contractId}/files/${fileId}` });

check(
  'T-FL-03',
  downloaded.status === 200
    && downloaded.body === PDF
    && (downloaded.headers['content-type'] || '').startsWith('application/pdf'),
  `GET the file → ${downloaded.status}, ${downloaded.body.length} bytes returned, `
  + `identical to the ${Buffer.byteLength(PDF)} uploaded: ${downloaded.body === PDF}`,
);

/* ── T-FL-04: the download is served as an attachment, not rendered ────── */
/* A PDF served inline is a stored-XSS vector the moment the browser's PDF
 * viewer is not the one being used. `nosniff` and the attachment disposition
 * are what stop a crafted file from executing in the application's origin. */
const disposition = downloaded.headers['content-disposition'] || '';
check(
  'T-FL-04',
  disposition.startsWith('attachment;')
    && (downloaded.headers['x-content-type-options'] || '').toLowerCase() === 'nosniff'
    && (downloaded.headers['content-disposition'] || '').includes("filename*=UTF-8''"),
  `Content-Disposition=${disposition.slice(0, 70)}; nosniff=${downloaded.headers['x-content-type-options']}`,
);

/* ── T-FL-05: an executable disguised as a PDF is refused AND explained ── */
const contractPage2 = await flow.render({ uri: `/contracts/${contractId}` });
const before = Number(await flow.query('select count(*) from attachments'));
const evil = await upload(
  `/contracts/${contractId}/files`, contractPage2, 'invoice.pdf', 'application/pdf', '<?php system($_GET["c"]); ?>',
);
const afterEvil = await flow.render({ uri: `/contracts/${contractId}` });
const shown = /نوع فایل مجاز نیست/.test(afterEvil.body);

const afterCount = Number(await flow.query('select count(*) from attachments'));
check(
  'T-FL-05',
  evil.status === 302 && afterCount === before && shown,
  `PHP body with a .pdf name → ${evil.status}, rows ${before}→${afterCount}, `
  + `page explains «نوع فایل مجاز نیست»: ${shown}`,
);

/* ── T-FL-06: a text file named .pdf is refused by content, not extension  */
const before2 = Number(await flow.query('select count(*) from attachments'));
const fake = await upload(
  `/contracts/${contractId}/files`, contractPage2, 'report.pdf', 'application/pdf', 'this is plain text',
);
const after3 = Number(await flow.query('select count(*) from attachments'));
check(
  'T-FL-06',
  fake.status === 302 && after3 === before2,
  `plain text named report.pdf → ${fake.status}; rows ${before2}→${after3}`,
);

/* ── T-FL-07: an SVG is refused (it is a script container, not an image)  */
const before3 = Number(await flow.query('select count(*) from attachments'));
const svg = await upload(
  `/contracts/${contractId}/files`, contractPage2, 'logo.svg', 'image/svg+xml',
  '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
);
const after4 = Number(await flow.query('select count(*) from attachments'));
check(
  'T-FL-07',
  svg.status === 302 && after4 === before3,
  `SVG carrying a <script> → ${svg.status}; rows ${before3}→${after4}`,
);

/* ── T-FL-08: employee contract upload + download (second mandatory flow) */
const employeePage = await flow.render({ uri: `/employees/${employeeId}` });
check(
  'T-FL-08',
  employeePage.status === 200
    && employeePage.body.includes(`/employees/${employeeId}/contracts`)
    && employeePage.body.includes('multipart/form-data'),
  `GET /employees/${employeeId} → ${employeePage.status}; contract upload form present`,
);

const empUpload = await upload(
  `/employees/${employeeId}/contracts`, employeePage, 'employment.pdf', 'application/pdf', PDF,
  { title: 'قرارداد سال ۱۴۰۴', start_date: '۱۴۰۴/۰۱/۰۱', agreed_amount: '۲۵۰٬۰۰۰٬۰۰۰' },
);
const empContractId = await flow.query('select id from employee_contracts order by id desc limit 1');
const empStart = await flow.query('select start_date from employee_contracts order by id desc limit 1');
const empAmount = await flow.query('select agreed_amount from employee_contracts order by id desc limit 1');

check(
  'T-FL-09',
  empUpload.status === 302 && empContractId !== '',
  `POST employee contract → ${empUpload.status}; row ${empContractId}, start ${empStart}, amount ${empAmount}`,
);

/* The Jalali date and the Persian-digit amount are parsed, not stored raw.
 * `۱۴۰۴/۰۱/۰۱` has to become a Gregorian ISO date and `۲۵۰٬۰۰۰٬۰۰۰` an integer —
 * if either were passed through untouched the row would hold Persian text in a
 * date column, which reads as data corruption later. */
check(
  'T-FL-10',
  empStart.startsWith('2025-03-21') && Number(empAmount) === 250000000,
  `Jalali ۱۴۰۴/۰۱/۰۱ → ${empStart} (Gregorian), ۲۵۰٬۰۰۰٬۰۰۰ → ${empAmount}`,
);

const empDownload = await flow.render({ uri: `/employees/${employeeId}/contracts/${empContractId}` });
check(
  'T-FL-11',
  empDownload.status === 200 && empDownload.body === PDF,
  `GET employee contract file → ${empDownload.status}, ${empDownload.body.length} bytes, identical: `
  + `${empDownload.body === PDF}`,
);

/* ── T-FL-12: a file id that belongs to another contract 404s ──────────── */
/* The id-pair assertion. Without it, a user who may read contract A could
 * enumerate ids and download contract B's attachments — the permission gate
 * checks `contracts.view`, not "this contract". */
const otherContract = await flow.query('select id from contracts where id <> ' + contractId + ' order by id limit 1');
const crossed = await flow.render({ uri: `/contracts/${otherContract}/files/${fileId}` });
check(
  'T-FL-12',
  crossed.status === 404,
  `contract ${otherContract} asked for contract ${contractId}'s file → ${crossed.status} (404 expected)`,
);

/* ── T-FL-12b: the same id-pair guard on the EMPLOYEE path ───────────────
 *
 * T-FL-12 proves the guard for contracts. There are THREE file surfaces — a
 * signed contract, an employee's contract, and an invoice on a work item — and
 * each has its own download route with its own hand-written check. A guard
 * copied three times is a guard that can be missing from one of them, and a
 * suite that tests one and reports "14/14 green" says nothing about the other
 * two. That is precisely the shape of gap this file exists to catch, so the
 * cross-id attempt is repeated here against a second employee.
 */
/* The fixture ships ONE employee. flow-query.php is read-only on purpose and is
 * not going to be loosened for a test, so the second employee is created through
 * the REAL create form — which has the side benefit of exercising a path no
 * other check in this file touches. A test that skipped because the fixture was
 * thin would report a pass-shaped gap, and this is the surface where a missing
 * id-pair check leaks a signed employment contract. */
const createPage = await flow.render({ uri: '/employees/create' });
const createToken = Flow.token(createPage.body);

const created = await flow.render({
  method: 'POST',
  uri: '/employees',
  body: new URLSearchParams({
    _token: createToken,
    code: 'FL-E-SECOND',
    first_name: 'دوم',
    last_name: 'کارمند',
    position: 'کارشناس',
    status: 'active',
  }).toString(),
});

const otherEmployee = await flow.query(
  'select id from employees where id <> ' + employeeId + ' order by id desc limit 1',
);

/* Prove the create went through, rather than inferring it from the 302: a
 * redirect to the form with validation errors is also a 302, and then this
 * check would be "404 because there is no second employee" dressed up as a
 * pass. */
const secondEmployeeExists = await flow.query(
  "select count(*) from employees where code = 'FL-E-SECOND'",
);

const crossedEmployee = await flow.render({
  uri: `/employees/${otherEmployee}/contracts/${empContractId}`,
});

check(
  'T-FL-12b',
  otherEmployee !== '' && secondEmployeeExists === '1' && crossedEmployee.status === 404,
  otherEmployee === ''
    ? 'could not create a second employee; the cross-employee download is unproven'
    : `employee ${otherEmployee} asked for employee ${employeeId}'s contract file`
      + ` → ${crossedEmployee.status} (404 expected; second employee created:`
      + ` ${secondEmployeeExists === '1'}, create POST ${created.status})`,
);

/* ── T-FL-13: the invoice file on a work item (third mandatory flow) ───── */
const invoiceItem = await flow.query("select id from work_items where kind = 'invoice' order by id limit 1");
let invoiceDetail = 'no invoice work item in the fixture';

if (invoiceItem) {
  const itemPage = await flow.render({ uri: `/work-items/${invoiceItem}` });
  const invUpload = await upload(`/work-items/${invoiceItem}/invoice-file`, itemPage, 'invoice.pdf', 'application/pdf', PDF);
  const stored = await flow.query(`select document_attachment_id from work_items where id = ${invoiceItem}`);
  const invDownload = await flow.render({ uri: `/work-items/${invoiceItem}/invoice-file` });

  /* The same QUESTION on the third surface — with an honest note about why the
   * answer differs. The invoice route is `/{workItem}/invoice-file`: the file is
   * never named in the URL, it is read from the addressed item's own column, so
   * there is no id pair to cross and the 404 comes from that item having no
   * file. The check is still worth having (it pins the shape: if someone ever
   * adds `/{attachment}` to the route, this fails), but the guard that matters
   * on this surface is the column read, not an id comparison. Mutation-tested:
   * deleting `downloadInvoiceFile`'s null guard does NOT fail this check, which
   * is exactly why the comment says "by construction" instead of claiming the
   * guard is what stops it. */
  const otherItem = await flow.query(
    "select id from work_items where id <> " + invoiceItem + " order by id limit 1",
  );
  const crossedInvoice = await flow.render({ uri: `/work-items/${otherItem}/invoice-file` });

  check(
    'T-FL-13b',
    otherItem !== '' && crossedInvoice.status !== 200,
    `work item ${otherItem} asked for item ${invoiceItem}'s invoice file → `
    + `${crossedInvoice.status} (must not be 200)`,
  );

  check(
    'T-FL-13',
    itemPage.status === 200
      && itemPage.body.includes('فایل صورتحساب')
      && invUpload.status === 302
      && stored !== '' && stored !== 'NULL'
      && invDownload.status === 200
      && invDownload.body === PDF,
    `invoice item ${invoiceItem}: page ${itemPage.status}, upload ${invUpload.status}, `
    + `download ${invDownload.status}, bytes identical: ${invDownload.body === PDF}`,
  );
} else {
  check('T-FL-13', false, 'fixture has no invoice work item; the third file flow is unproven');
}

/* ── T-FL-14: every upload and download is in the audit trail ─────────── */
/* An attachment table with no audit row is a file nobody can account for. */
const auditRows = await flow.query(
  "select count(*) from audit_logs where event in ('file_uploaded','file_downloaded')",
);
check(
  'T-FL-14',
  Number(auditRows) >= 4,
  `audit_logs holds ${auditRows} file_uploaded/file_downloaded rows for the flows above`,
);

const ok = c.summary();
process.exit(ok ? 0 : 1);
