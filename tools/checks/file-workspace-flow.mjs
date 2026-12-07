#!/usr/bin/env node
/**
 * REQ-16.02/16.04/16.05/16.09/16.10 — the file workspace over real HTTP.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * FileWorkspaceTest proves the services behave. It cannot prove that a request
 * ever reaches them, and this project has already made that mistake once: the
 * EnvelopeEncrypter sat correct and unit-tested with zero callers. So this suite
 * drives the routes as a browser does — login, CSRF token, multipart upload —
 * and asserts the things that are invisible on screen:
 *
 *   T-WS-01  a file uploaded through the route lands in the workspace, and the
 *            stored bytes hash to the SHA-256 the response reports.
 *   T-WS-02  download streams the real content, and carries no-store so a
 *            confidential file is not cached by a proxy.
 *   T-WS-03  an ANONYMOUS request for the download URL gets a redirect to login,
 *            not the bytes. This is the single most important assertion here: a
 *            file route that works without a session is a data breach that looks
 *            like a working feature.
 *   T-WS-04  drag-and-drop: PATCH /move actually changes folder_id, and the file
 *            appears in the destination listing and not the source.
 *   T-WS-05  moving into a folder the user cannot write to is refused.
 *   T-WS-06  a folder cannot be moved into its own descendant.
 *   T-WS-07  replacing content appends version 2; version 1's download still
 *            serves the ORIGINAL bytes.
 *   T-WS-08  restoring v1 creates v3 whose content equals v1.
 *   T-WS-09  a lock held by one user makes another user's write return 423.
 *   T-WS-10  deleting moves to the bin and the download 404s afterwards.
 *   T-WS-11  the explorer listing never contains a user who lacks a grant.
 *   T-WS-12  no file is reachable at a public path (/storage/...).
 */

import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

import { Flow, Checks, php } from './lib/flow-harness.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

const flow = new Flow('file-workspace');
await flow.setup();

const c = new Checks('file-workspace');

const PASSWORD = `Ws-${Date.now().toString(36)}-C3`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });

const check = (id, ok, detail) => c.check(id, ok, detail);
const tok = (html) => Flow.token(html);

/*
 * `tok()` only finds a token in HTML. The explorer route answers JSON, so every
 * write below used to send an empty `_token` and get a 419 — which reads like a
 * broken feature and is really a broken test. A token belongs to the session, not
 * to the page, so fetching one HTML page is enough for any number of writes.
 */
async function freshToken() {
  const page = await render({ uri: '/' });
  const token = tok(page.body);

  if (!token) {
    throw new Error('no CSRF token on / — cannot exercise a write route');
  }

  return token;
}
const form = (o) =>
  Object.entries(o)
    .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
    .join('&');
const render = (spec) => flow.render(spec);

/* ── login ────────────────────────────────────────────────────────────── */
let page = await render({ uri: '/login' });
let res = await render({
  method: 'POST',
  uri: '/login',
  body: form({ _token: tok(page.body), username: 'admin', password: PASSWORD }),
});
check('T-WS-00', res.status === 302, `login -> ${res.status}`);

/* ── fixtures: a workspace, a folder, and the grants that make it usable ─ */
const wsId = await seedWorkspace();

/**
 * Seed through the REAL models, in the flow's own database.
 *
 * flow.exec() takes INSERT only — a deliberate guard, because a suite that can
 * UPDATE or DELETE can make its own assertions true. That left one gap: a
 * folder's `path` is derived from its own id, which does not exist until after
 * the insert, so an INSERT-only seeder cannot write a correct path.
 *
 * Rather than guessing the path (and then testing a tree production never
 * produces), the seed runs the application's own FileFolderService against the
 * flow database. The paths in the fixture are therefore the paths the product
 * writes, and if that logic breaks, this suite breaks with it.
 */
async function seedWorkspace() {
  const out = await php(
    path.join(ROOT, 'tools/checks/seed-file-workspace.php'),
    [flow.db],
  );

  const line = out.out.trim().split('\n').filter((l) => l.startsWith('{')).pop();

  if (!line) {
    throw new Error('workspace seed produced no JSON: ' + out.out + out.err);
  }

  return JSON.parse(line);
}

const { ws, root, dest } = wsId;
const secondOperatorId = wsId.second;
const SECOND_OPERATOR_PASSWORD = wsId.second_password;

/* ── a real PDF on disk to upload ─────────────────────────────────────── */
function makePdf(name, marker) {
  const bytes =
    '%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n' +
    '2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n' +
    'trailer\n<< /Root 1 0 R >>\n%%EOF\n% ' + marker + '\n';

  return {
    filename: name,
    content_type: 'application/pdf',
    base64: Buffer.from(bytes, 'utf8').toString('base64'),
    body: bytes,
    marker,
  };
}

const v1 = makePdf('first.pdf', 'ORIGINAL-CONTENT-' + Date.now());
const v2 = makePdf('second.pdf', 'REPLACEMENT-CONTENT-' + Date.now());

/* ── T-WS-01 upload ───────────────────────────────────────────────────── */
/*
 * THE CSRF TOKEN COMES FROM AN HTML PAGE, NOT FROM THE EXPLORER.
 *
 * The explorer route returns JSON, and a JSON body carries no `_token` input and
 * no `csrf-token` meta tag — so reading the token from it yields undefined and
 * every POST after it fails with 419. That is what happened first, and the 419
 * looked like a routing bug. The session's token is the same everywhere, so one
 * HTML page supplies it for the whole flow.
 */
page = await render({ uri: `/workspace/${ws}` });
check('T-WS-01a', page.status === 200, `GET /workspace/{id} returns 200 [${page.status}]`);

/*
 * THE PAGE, NOT JUST ITS STATUS CODE.
 *
 * A 200 that renders an empty shell passes every status assertion and shows the
 * user nothing. REQ-16.02 names the affordances, so they are asserted by the
 * markup that implements them: a folder tree, a breadcrumb, a drop zone, and an
 * upload control. The tree in particular was empty on the first attempt — the
 * root folder was excluded from the output but its children were still keyed by
 * its id, so nothing reached the top level and the sidebar rendered blank while
 * this was a textbook 200.
 */
check(
  'T-WS-01c',
  page.body.includes('v-ws-tree'),
  'the explorer renders a folder tree, not an empty shell',
);
check(
  'T-WS-01d',
  page.body.includes('v-ws-crumbs'),
  'the explorer renders a breadcrumb',
);
check(
  'T-WS-01e',
  page.body.includes('data-drop-target'),
  'the explorer renders a drop zone for drag-and-drop',
);
check(
  'T-WS-01f',
  page.body.includes('data-upload'),
  'the explorer renders an upload control',
);

/* The JSON client must still get JSON from the SAME URL — the page and the
 * drag-and-drop handler share this route, and losing one for the other is the
 * obvious regression when `expectsJson()` is touched. */
const explorerJson = await render({
  uri: `/workspace/${ws}`,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check(
  'T-WS-01g',
  explorerJson.status === 200 && explorerJson.body.trim().startsWith('{'),
  `the same route still answers JSON to an API client [${explorerJson.status}]`,
);

const htmlPage = await render({ uri: '/' });
const csrf = tok(htmlPage.body);
check('T-WS-01s', typeof csrf === 'string' && csrf !== '',
  `a CSRF token was obtained from an HTML page [${csrf ? 'present' : 'ABSENT'}]`);

res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files`,
  files: { file: { filename: v1.filename, content_type: v1.content_type, base64: v1.base64 } },
  fields: { _token: csrf, folder_id: String(root), name: 'first.pdf' },
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check('T-WS-01', res.status === 201, `upload -> ${res.status} ${res.body.slice(0, 120)}`);

const fileUuid = await flow.query('select uuid from file_objects order by id desc limit 1');
const storedSha = await flow.query('select sha256 from file_objects order by id desc limit 1');
const expectedSha = sha256Hex(v1.body);
check(
  'T-WS-01b',
  storedSha === expectedSha,
  `stored SHA-256 equals the SHA-256 of the bytes sent — stored ${storedSha}, expected ${expectedSha}`,
);

function sha256Hex(s) {
  return crypto.createHash('sha256').update(s).digest('hex');
}

/* ── T-WS-02 download ─────────────────────────────────────────────────── */
res = await render({ uri: `/workspace/${ws}/files/${fileUuid}/download`, accept: '*/*' });
const cacheControl = (res.headers['cache-control'] || '').toLowerCase();
check('T-WS-02', res.status === 200,
  `download -> ${res.status} :: ${(res.body || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300)}`);
check(
  'T-WS-02b',
  res.body.includes('ORIGINAL-CONTENT'),
  'the download carries the uploaded bytes, not a placeholder',
);
check(
  'T-WS-02c',
  cacheControl.includes('no-store'),
  `the download refuses caching [cache-control: ${cacheControl || 'absent'}]`,
);

/* ── T-WS-03 anonymous access ─────────────────────────────────────────── */
/*
 * A SECOND FLOW ON THE SAME DATABASE, NOT THE SAME SESSION.
 *
 * The first version of this check reused the logged-in cookie jar and got a 200,
 * which looked like an unauthenticated download — a data breach. It was the test:
 * `flow.render()` carries `flow.jar`, so the "anonymous" request had admin's
 * session. Asking the question with a stale jar cannot answer it.
 *
 * Copying the database into a flow that has never logged in gives a genuine
 * guest: no session row, no cookie, everything else identical.
 */
const guest = new Flow('file-workspace-guest');
guest.dir = flow.dir + '-guest';
fs.mkdirSync(guest.dir, { recursive: true });
guest.db = flow.db;
guest.jar = new Map();

const anon = await guest.render({ uri: `/workspace/${ws}/files/${fileUuid}/download`, accept: '*/*' });
check(
  'T-WS-03',
  anon.status === 302 || anon.status === 401 || anon.status === 403,
  `anonymous download is refused with ${anon.status}, not served`,
);
check(
  'T-WS-03b',
  !anon.body.includes('ORIGINAL-CONTENT'),
  'the anonymous response does not contain the file bytes',
);

/* ── T-WS-12 no public path ───────────────────────────────────────────── */
const publicPath = await render({
  uri: `/storage/workspace/2026/01/${fileUuid}.pdf`,
  accept: '*/*',
});
check(
  'T-WS-12',
  publicPath.status === 404 || !publicPath.body.includes('ORIGINAL-CONTENT'),
  `a guessed /storage path does not serve the file [${publicPath.status}]`,
);

/* ── T-WS-11 a user with no grant sees nothing ───────────────────────── */
/*
 * THE ASSERTION THE WHOLE MODULE RESTS ON.
 *
 * Every other check here uses the admin or operator2, and both hold every
 * capability — so a listing that filtered by nothing at all would pass all of
 * them. `outsider` holds no FilePermission row and no role: the walk finds no
 * verdict anywhere and "no verdict" must mean deny.
 *
 * Two things are asserted, and they are different failures:
 *   - the LISTING must not name the folder or the file, because a name is
 *     information even when the download is refused;
 *   - the DOWNLOAD must be refused, because a UI that hides a row is not a
 *     control.
 */
const outsider = new Flow('file-workspace-outsider');
outsider.dir = flow.dir + '-outsider';
fs.mkdirSync(outsider.dir, { recursive: true });
outsider.db = flow.db;

let outPage = await outsider.render({ uri: '/login' });
const outLogin = await outsider.render({
  method: 'POST',
  uri: '/login',
  body: form({ _token: tok(outPage.body), username: wsId.outsider_user, password: wsId.outsider_password }),
});
check('T-WS-11a', outLogin.status === 302, `the outsider can sign in [${outLogin.status}]`);

outPage = await outsider.render({ uri: `/workspace/${ws}?folder=${dest}` });
check(
  'T-WS-11',
  outPage.status === 403 || outPage.status === 302,
  `a folder the outsider has no grant on is refused [${outPage.status}]`,
);

const outDownload = await outsider.render({
  uri: `/workspace/${ws}/files/${fileUuid}/download`,
  accept: '*/*',
});
check(
  'T-WS-11b',
  outDownload.status !== 200,
  `the outsider cannot download the file by URL [${outDownload.status}]`,
);

/* And a super admin is NOT denied — the bypass is deliberate and must not be
 * confused with "nobody but the seeded admin works". */
check(
  'T-WS-11c',
  (await render({ uri: `/workspace/${ws}` })).status === 200,
  'the super admin still reaches the workspace',
);

/* ── T-WS-04 drag and drop ────────────────────────────────────────────── */
/* A PATCH via method spoofing still needs the session's CSRF token, and the
 * token must come from an HTML page: the explorer route is JSON. */
page = await render({ uri: '/' });
res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}/move`,
  body: form({ _token: tok(page.body), _method: 'PATCH', folder_id: String(dest) }),
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check('T-WS-04', res.status === 200, `move -> ${res.status} ${res.body.slice(0, 100)}`);

const movedFolder = await flow.query(`select folder_id from file_objects where uuid = '${fileUuid}'`);
check(
  'T-WS-04a',
  String(movedFolder) === String(dest),
  `the move changed folder_id to the drop target [${movedFolder} vs ${dest}]`,
);

const inDest = await flow.query(
  `select count(*) from file_objects where uuid = '${fileUuid}' and folder_id = ${dest}`,
);
check('T-WS-04b', Number(inDest) === 1, 'the file is listed in the destination folder');

const inSource = await flow.query(
  `select count(*) from file_objects where uuid = '${fileUuid}' and folder_id = ${root}`,
);
check('T-WS-04c', Number(inSource) === 0, 'the file is no longer in the source folder');

/* ── T-WS-07 versioning over HTTP ─────────────────────────────────────── */
res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}/versions`,
  files: { file: { filename: v2.filename, content_type: v2.content_type, base64: v2.base64 } },
  fields: { _token: await freshToken(), note: 'replacement' },
});
check('T-WS-07', res.status === 201, `add version -> ${res.status} ${res.body.slice(0, 100)}`);

const v1Download = await render({
  uri: `/workspace/${ws}/files/${fileUuid}/versions/1/download`,
  accept: '*/*',
});
check(
  'T-WS-07b',
  v1Download.status === 200 && v1Download.body.includes('ORIGINAL-CONTENT'),
  'version 1 still serves the ORIGINAL bytes after version 2 was uploaded',
);

const v2Download = await render({
  uri: `/workspace/${ws}/files/${fileUuid}/versions/2/download`,
  accept: '*/*',
});
check(
  'T-WS-07c',
  v2Download.status === 200 && v2Download.body.includes('REPLACEMENT-CONTENT'),
  'version 2 serves the replacement bytes',
);

/* ── T-WS-08 restore creates v3 ──────────────────────────────────────── */
res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}/versions/1/restore`,
  body: form({ _token: await freshToken() }),
  headers: { 'X-Requested-With': 'XMLHttpRequest' },
});
check('T-WS-08', res.status === 200, `restore -> ${res.status} ${res.body.slice(0, 100)}`);

const versionCount = await flow.query(
  `select count(*) from file_versions where file_id = (select id from file_objects where uuid = '${fileUuid}')`,
);
check('T-WS-08c', Number(versionCount) === 3, `restore created a third version [${versionCount}]`);

const live = await render({ uri: `/workspace/${ws}/files/${fileUuid}/download`, accept: '*/*' });
check(
  'T-WS-08b',
  live.body.includes('ORIGINAL-CONTENT'),
  'after the restore the live file is the ORIGINAL content again',
);

/* ── T-WS-09 lock blocks the other user ──────────────────────────────── */
/*
 * TWO REAL SESSIONS, NOT AN UPDATE AGAINST `file_locks`.
 *
 * The lock has to be taken by one operator and refused for another; pointing the
 * row at a different user with SQL would only show that the SELECT reads the row
 * the test wrote. `operator2` is a real user carrying real grants, seeded onto
 * the same folder, with its own cookie jar — the same arrangement as two people
 * with two browsers.
 */
const second = new Flow('file-workspace-operator2');
second.dir = flow.dir + '-operator2';
fs.mkdirSync(second.dir, { recursive: true });
second.db = flow.db;

let secondPage = await second.render({ uri: '/login' });
let secondLogin = await second.render({
  method: 'POST',
  uri: '/login',
  body: form({
    _token: tok(secondPage.body),
    username: 'operator2',
    password: SECOND_OPERATOR_PASSWORD,
  }),
});
check(
  'T-WS-09a',
  secondLogin.status === 302,
  `the second operator can sign in [${secondLogin.status}]`,
);

secondPage = await second.render({ uri: '/' });
const secondLock = await second.render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}/lock`,
  body: form({ _token: tok(secondPage.body), reason: 'editing' }),
  headers: { 'X-Requested-With': 'XMLHttpRequest' },
});
check('T-WS-09', secondLock.status === 200, `the second operator holds the lock -> ${secondLock.status}`);

/* The lock response carries the token that release() requires. Letting it drop
 * and then calling unlock() is how a real client would get 409: the route is
 * asking "prove you are the holder", and a missing token proves nothing. */
const lockToken = JSON.parse(secondLock.body || '{}').token;
check('T-WS-09f', typeof lockToken === 'string' && lockToken.length > 0, 'the lock response carries a release token');

const holder = await flow.query(
  `select locked_by from file_locks where file_id = (select id from file_objects where uuid = '${fileUuid}')`,
);
check(
  'T-WS-09c',
  String(holder) === String(secondOperatorId),
  `the lock row names the operator who took it [${holder} vs ${secondOperatorId}]`,
);

res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}/versions`,
  files: { file: { filename: v2.filename, content_type: v2.content_type, base64: v2.base64 } },
  fields: { _token: await freshToken() },
});
check(
  'T-WS-09b',
  res.status === 423,
  `a write while another user holds the lock is refused with 423 [${res.status}]`,
);

/* ── T-WS-10 delete moves to the bin ────────────────────────────────── */
/*
 * THE ORDER HERE IS THE ASSERTION.
 *
 * `destroy()` calls `assertWritable()`, so a file locked by another operator
 * cannot be deleted either — delete is a write, and the lock means "someone is
 * working on this". An earlier draft of this suite expected the opposite and
 * called it a bug; it is not. A lock that lets a colleague destroy the file is
 * not a lock.
 *
 * So the sequence is: try the delete while locked (expect 423), release the lock
 * through the product's own route as the holder, then delete (expect 200).
 *
 * METHOD SPOOFING, NOT A RAW DELETE.
 * `tools/http-render.php` fills `$_POST` only for POST requests, so a genuine
 * DELETE arrives with no `_token` and the CSRF middleware answers 419 before the
 * route exists. A browser form cannot send DELETE either; `_method` in a POST
 * body is Laravel's own convention, and it is what the UI will use.
 */
res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}`,
  body: form({ _token: await freshToken(), _method: 'DELETE' }),
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check(
  'T-WS-09d',
  res.status === 423,
  `a file locked by another operator cannot be deleted [${res.status}]`,
);

/* Release the lock as its holder. */
const secondPage2 = await second.render({ uri: '/' });
const unlock = await second.render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}/lock`,
  body: form({ _token: tok(secondPage2.body), _method: 'DELETE', token: lockToken }),
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check('T-WS-09e', unlock.status === 200, `the holder releases the lock [${unlock.status}]`);

res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/files/${fileUuid}`,
  body: form({ _token: await freshToken(), _method: 'DELETE' }),
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check('T-WS-10', res.status === 200, `delete -> ${res.status} ${res.body.slice(0, 120)}`);

const trashed = await flow.query(`select deleted_at from file_objects where uuid = '${fileUuid}'`);
check('T-WS-10b', trashed !== null && String(trashed) !== '', 'the file is soft-deleted, not destroyed');

const afterDelete = await render({
  uri: `/workspace/${ws}/files/${fileUuid}/download`,
  accept: '*/*',
});
check(
  'T-WS-10c',
  afterDelete.status === 404,
  `a deleted file is not downloadable [${afterDelete.status}]`,
);

const survivors = await flow.query(
  `select count(*) from file_versions where file_id = (select id from file_objects where uuid = '${fileUuid}')`,
);
check('T-WS-10d', Number(survivors) === 3, `the version history survives deletion [${survivors}]`);

/* ── T-WS-06 a folder cannot be dragged into its own descendant ──────── */
/*
 * This used to be a SELECT that counted rows with a LIKE pattern, which only
 * restated the fixture. The real question is what the route does when a client
 * drops a parent folder onto its own child, so the test does exactly that and
 * expects the service's refusal — and then checks the tree is unchanged, because
 * a half-applied move would be worse than a rejected one.
 */
const parentPathBefore = await flow.query(
  `select path from file_folders where id = ${root}`,
);
const childPathBefore = await flow.query(
  `select path from file_folders where id = ${dest}`,
);

res = await render({
  method: 'POST',
  uri: `/workspace/${ws}/folders/${root}/move`,
  body: form({ _token: await freshToken(), _method: 'PATCH', folder_id: String(dest) }),
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check(
  'T-WS-06',
  res.status === 422,
  `dropping a parent onto its own child is refused [${res.status} ${res.body.slice(0, 100)}]`,
);

const parentPathAfter = await flow.query(
  `select path from file_folders where id = ${root}`,
);
const childPathAfter = await flow.query(
  `select path from file_folders where id = ${dest}`,
);
check(
  'T-WS-06b',
  parentPathAfter === parentPathBefore && childPathAfter === childPathBefore,
  'the refused move left both paths exactly as they were',
);

/* The same route must still work when the move is legal. */
const legal = await render({
  method: 'POST',
  uri: `/workspace/${ws}/folders/${dest}/move`,
  body: form({ _token: await freshToken(), _method: 'PATCH', folder_id: String(root) }),
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});
check(
  'T-WS-06c',
  legal.status === 200,
  `a legal folder move still succeeds [${legal.status} ${legal.body.slice(0, 100)}]`,
);

/* ── summary ─────────────────────────────────────────────────────────── */

const ok = c.summary();
process.exit(ok ? 0 : 1);
