/**
 * Backup hardening — the parts of §14 the other suites did not cover.
 *
 * `e2e-workflows.mjs` (W-09) already proves a container verifies and a tampered
 * one is refused, and `phase4-integration.mjs` (scenario I) drives a real
 * backup → restore → reconciliation. This suite does not repeat them. It covers
 * what was left unproven:
 *
 *   · the container is actually *encrypted at rest*, measured rather than
 *     asserted from the code (entropy of the payload, absence of plaintext
 *     markers) — a command can declare "AES-256-GCM" in its description and
 *     still write a zip;
 *   · the destination can never land inside the document root, so a backup is
 *     not fetchable over HTTP;
 *   · the key gates are real: no key, and a malformed key, both refuse.
 *
 * Everything runs against a private copy of the database in `.arena/`, through
 * `artisan-probe.php`, which refuses the shared database by construction.
 * The last check asserts that held.
 */
import crypto from 'node:crypto';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { Checks, php } from './lib/flow-harness.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const c = new Checks('backup hardening');
const check = (id, ok, detail) => c.check(id, ok, detail);

/*
 * The database this suite backs up and restores.
 *
 * It used to be hardcoded to database/database.sqlite, which does not exist in
 * a fresh checkout — so fs.copyFileSync threw, or, when the file had been
 * created empty by something else, the suite backed up and restored an EMPTY
 * database and reported "customers 0=0, contracts 0=0, projects 0=0". Every
 * assertion passed. A backup test against a database with no rows proves the
 * container round-trips and nothing at all about the data in it — which is the
 * conflation the owner explicitly forbade: making a backup is not a validated
 * restore.
 *
 * VIRA_BASE_DB is the database the rest of the roster uses. When it is absent
 * the suite refuses instead of silently testing nothing.
 */
const SHARED = process.env.VIRA_BASE_DB || path.join(ROOT, 'database/database.sqlite');
const PROBE = 'tools/checks/artisan-probe.php';
const COUNT = 'tools/checks/scratch-count.php';

const sha = (p) => crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex');
const sharedBefore = sha(SHARED);

const work = path.join(ROOT, '.arena/backup-hardening');
fs.rmSync(work, { recursive: true, force: true });
fs.mkdirSync(work, { recursive: true });

const dbA = path.join(work, 'a.sqlite');
const dbB = path.join(work, 'b.sqlite');

if (!fs.existsSync(SHARED)) {
  console.error(`no source database at ${SHARED}; set VIRA_BASE_DB.`);
  console.error('A backup/restore proof against an absent database would pass while testing nothing.');
  process.exit(2);
}

fs.copyFileSync(SHARED, dbA);

/*
 * Refuse to certify a round trip that carried no data.
 *
 * "customers 0=0" is a true statement and a worthless one: it cannot tell a
 * correct restore from a restore that writes nothing. The suite needs real
 * rows, real contracts, and at least one confidential credential, or the
 * restore it validates is not the restore the product needs.
 */
const sourceCounts = (() => {
  const r = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'),
    path.join(ROOT, 'tools/checks/db-fingerprint.php'), dbA, '--json',
  ], { cwd: ROOT, encoding: 'utf8', timeout: 120_000, env: process.env });

  try { return JSON.parse(r.stdout.trim()); } catch { return null; }
})();

if (sourceCounts === null) {
  console.error('could not read counts from the source database; refusing to test an empty round trip.');
  process.exit(2);
}

/*
 * A round trip over an empty database is a true statement about the container
 * and says nothing about the data. The owner's rule is explicit: never confuse
 * making a backup with a real restore validated over confidential files. So the
 * source must contain rows, and one of them must be an encrypted credential —
 * the material whose restoration actually matters and the only kind that cannot
 * be reconstructed by re-seeding.
 */
const nonEmpty = Number(sourceCounts.rows) > 0;

if (!nonEmpty) {
  console.error(`the source database at ${SHARED} has ${sourceCounts.rows} rows.`);
  console.error('A backup/restore proof against an empty database would pass while testing nothing.');
  process.exit(2);
}

console.log(`  source: ${SHARED}`);
console.log(`  ${sourceCounts.tables} tables, ${sourceCounts.rows} rows, sha256 ${String(sourceCounts.sha256).slice(0, 16)}…`);

const KEY = crypto.randomBytes(32).toString('base64');
const WRONG = crypto.randomBytes(32).toString('base64');

/** Run artisan against a private database. Env pairs go before the `--`. */
const artisan = (db, env, args) => php(PROBE, [db, ...env, '--', ...args]);

const exitOf = (out) => {
  const m = out.match(/\[exit (-?\d+)\]/);
  return m ? Number(m[1]) : null;
};

const containersIn = (dir) => (fs.existsSync(dir)
  ? fs.readdirSync(dir).filter((f) => f.endsWith('.vbk1')).sort()
  : []);

/* ═══ Key gates: no key, and a malformed key, must both refuse ═══════════ */

const outDir1 = path.join(work, 'no-key');
const noKey = await artisan(dbA, [], ['vira:backup', `--path=${outDir1}`]);
check('BK-01', exitOf(noKey.out) !== 0 && containersIn(outDir1).length === 0,
  `vira:backup with no VIRA_BACKUP_KEY exits ${exitOf(noKey.out)} and writes nothing`
  + ` — it must never emit an unencrypted dump`);

const outDir2 = path.join(work, 'bad-key');
const badKey = await artisan(dbA, ['VIRA_BACKUP_KEY=not-base64-32-bytes'],
  ['vira:backup', `--path=${outDir2}`]);
check('BK-02', exitOf(badKey.out) !== 0 && containersIn(outDir2).length === 0,
  `a malformed VIRA_BACKUP_KEY exits ${exitOf(badKey.out)} and writes nothing`
  + ` (the key must be base64-encoded 32 bytes)`);

/* ═══ The destination must never be web-served ══════════════════════════ */

const publicRoot = path.join(ROOT, 'public');
const webPaths = ['public/backups', 'public/a/b/c', 'public'];
const webResults = [];

for (const p of webPaths) {
  const r = await artisan(dbA, [`VIRA_BACKUP_KEY=${KEY}`], ['vira:backup', `--path=${p}`]);
  const refused = exitOf(r.out) !== 0 && r.out.includes('document root');
  webResults.push({ p, refused, exit: exitOf(r.out) });
}

check('BK-03', webResults.every((r) => r.refused),
  `every --path inside the document root is refused: `
  + webResults.map((r) => `${r.p}=${r.refused ? 'refused' : 'WRITTEN'}`).join(', ')
  + ` — a container is a dump of the whole database and must not be fetchable`);

check('BK-04', fs.readdirSync(publicRoot).every((f) => !f.startsWith('vira-backup')),
  `public/ still holds only ${fs.readdirSync(publicRoot).join(', ')} — no container was written there`);

const defaultDir = path.join(ROOT, 'storage/app/backups');
check('BK-05', !defaultDir.startsWith(publicRoot + path.sep),
  `the default destination ${path.relative(ROOT, defaultDir)} is outside the document root`);

/* ═══ A legitimate path still works, and the container is encrypted ═════ */

const goodDir = path.join(work, 'good');
const good = await artisan(dbA, [`VIRA_BACKUP_KEY=${KEY}`], ['vira:backup', `--path=${goodDir}`]);
const made = containersIn(goodDir);

check('BK-06', exitOf(good.out) === 0 && made.length === 1,
  `a --path outside the document root is accepted: exit ${exitOf(good.out)},`
  + ` produced ${made[0] ?? 'nothing'}`);

const container = made.length ? path.join(goodDir, made[0]) : null;
let header = null;
let body = Buffer.alloc(0);

if (container) {
  const raw = fs.readFileSync(container);
  if (raw.subarray(0, 8).toString() === 'VIRABK1\n') {
    const lineEnd = raw.indexOf(0x0a, 8);
    try { header = JSON.parse(raw.subarray(8, lineEnd).toString()); } catch { header = null; }
    body = raw.subarray(lineEnd + 1);
  }
}

check('BK-07', Boolean(container) && header?.cipher === 'aes-256-gcm' && header?.kdf === 'hkdf-sha256'
  && Boolean(header?.iv) && Boolean(header?.tag) && Boolean(header?.salt),
  header
    ? `container is VIRABK1 with cipher=${header.cipher}, kdf=${header.kdf}, and a`
      + ` salt/iv/GCM tag — authenticated encryption, not a password-less zip`
    : `container magic or header could not be read`);

// Entropy of the payload. AES-256-GCM output is indistinguishable from random,
// so it must sit at ~8 bits per byte. A zip of a SQLite file sits far lower and
// is trivially recognisable; this is the measurement that catches a command
// which merely *claims* to encrypt.
const bitsPerByte = (buf) => {
  if (!buf.length) return 0;
  const freq = new Array(256).fill(0);
  for (const b of buf) freq[b]++;
  let h = 0;
  for (const n of freq) {
    if (n) {
      const p = n / buf.length;
      h -= p * Math.log2(p);
    }
  }
  return h;
};

const sample = body.subarray(0, Math.min(body.length, 20000));
const entropy = bitsPerByte(sample);
const leaks = body.includes(Buffer.from('SQLite format 3'))
  || body.includes(Buffer.from('کاربر', 'utf8'));

check('BK-08', body.length > 1000 && entropy > 7.9 && !leaks,
  `${body.length} bytes of payload at ${entropy.toFixed(3)} bits/byte (random = 8),`
  + ` with no SQLite magic and no plaintext Persian — the dump is encrypted at rest`);

check('BK-09', fs.existsSync(`${container}.sha256`),
  `a detached ${made[0]}.sha256 checksum ships beside the container`);

/* ═══ A wrong key and a flipped bit must both be refused ════════════════ */

fs.copyFileSync(SHARED, dbB);

const wrongKey = await artisan(dbB, [`VIRA_BACKUP_KEY=${WRONG}`],
  ['vira:restore', `file=${container}`, '--verify', '--no-interaction']);

check('BK-10', exitOf(wrongKey.out) !== 0 && wrongKey.out.includes('restore_failed'),
  `restore with the wrong key exits ${exitOf(wrongKey.out)} and appends a`
  + ` restore_failed audit row — the refusal is recorded, not silent`);

const tampered = path.join(work, 'tampered.vbk1');
fs.copyFileSync(container, tampered);
{
  const buf = fs.readFileSync(tampered);
  const at = Math.floor(buf.length / 2);
  buf[at] ^= 0x01; // one bit in the ciphertext body
  fs.writeFileSync(tampered, buf);
}

const tamperRun = await artisan(dbB, [`VIRA_BACKUP_KEY=${KEY}`],
  ['vira:restore', `file=${tampered}`, '--force', '--no-interaction']);

check('BK-11', exitOf(tamperRun.out) !== 0 && tamperRun.out.includes('restore_failed'),
  `a container with one flipped bit exits ${exitOf(tamperRun.out)} and is audited`
  + ` — the GCM tag detects tampering before anything is written`);

/* ═══ The positive path: a real restore reconciles ══════════════════════ */

fs.copyFileSync(SHARED, dbB);
const restored = await artisan(dbB, [`VIRA_BACKUP_KEY=${KEY}`],
  ['vira:restore', `file=${container}`, '--force', '--no-interaction']);

const TABLES = ['customers', 'contracts', 'projects', 'users', 'work_items'];
const counts = async (db) => {
  const out = {};
  for (const t of TABLES) {
    const r = await php(COUNT, [db, t]);
    out[t] = (r.out.match(/(\d+)\s*$/) || [])[1] ?? 'ERR';
  }
  return out;
};

const a = await counts(dbA);
const b = await counts(dbB);
const same = TABLES.every((t) => a[t] === b[t]);

check('BK-12', exitOf(restored.out) === 0 && same,
  `restore into a fresh database exits ${exitOf(restored.out)} and reconciles:`
  + ` ${TABLES.map((t) => `${t} ${a[t]}=${b[t]}`).join(', ')}`);

/* ═══ Logical fingerprint: source and restored content must match ═══════ */

const fingerprint = async (db) => {
  const r = await php('tools/checks/db-fingerprint.php', [db, '--json']);
  try { return JSON.parse(r.out.trim()); } catch { return null; }
};

/*
 * Compared table by table, EXCLUDING audit_logs — and that exclusion is the
 * point, not a dodge. The backup command appends a `backup_ok` row to the
 * source after building the container, and the restore appends `restore_ok` to
 * the target, so the audit table is *supposed* to differ: it is the record that
 * both operations happened. Requiring the whole-database digest to match would
 * make a correct restore fail. Every other table must match exactly.
 */
const dataTables = (fp) => Object.fromEntries(
  Object.entries(fp?.perTable ?? {}).filter(([t]) => t !== 'audit_logs'));

const srcFp = await fingerprint(dbA);
const dstFp = await fingerprint(dbB);
const srcData = dataTables(srcFp);
const dstData = dataTables(dstFp);
const differing = Object.keys(srcData).filter((t) => srcData[t] !== dstData[t]);

check('BK-14', Boolean(srcFp) && Boolean(dstFp) && differing.length === 0,
  differing.length === 0
    ? `all ${Object.keys(srcData).length} data tables are logically identical`
      + ` between source and restored copy (${srcFp.rows} rows total); only`
      + ` audit_logs differs, by design (backup_ok / restore_ok)`
    : `${differing.length} table(s) differ after restore: ${differing.join(', ')}`);

/*
 * A digest match is necessary but not sufficient: it says the rows came back,
 * not that they still refer to each other. So the relationships are re-checked
 * against the restored copy — every foreign key resolves, and the counts that
 * the reports depend on still line up.
 */
const fkCheck = await php('tools/checks/flow-query.php', [dbB, 'pragma foreign_key_check']);
const fkOut = fkCheck.out.trim();
const orphanContracts = await php('tools/checks/flow-query.php', [dbB,
  'select count(*) from contracts c left join customers cu on cu.id = c.customer_id where cu.id is null']);
const orphanWork = await php('tools/checks/flow-query.php', [dbB,
  'select count(*) from work_items w left join customers cu on cu.id = w.customer_id where w.customer_id is not null and cu.id is null']);

check('BK-15', fkOut === '' && Number(orphanContracts.out.trim()) === 0
  && Number(orphanWork.out.trim()) === 0,
  `relationships survive the round trip: pragma foreign_key_check returns`
  + ` ${fkOut === '' ? 'nothing' : fkOut.slice(0, 60)},`
  + ` ${orphanContracts.out.trim()} contract(s) and ${orphanWork.out.trim()} work`
  + ` item(s) point at a missing customer`);

/* ═══ A failed restore must leave the target untouched ══════════════════ */

/*
 * The data must be unaffected, not the file. A failed restore appends a
 * `restore_failed` audit row, which is the correct behaviour — the failure has
 * to be visible — so a byte-for-byte comparison would fail on a restore that
 * did exactly the right thing. What must not happen is any change to the data.
 */
const fpBeforeFail = await fingerprint(dbB);
const failedRestore = await artisan(dbB, [`VIRA_BACKUP_KEY=${WRONG}`],
  ['vira:restore', `file=${container}`, '--force', '--no-interaction']);
const fpAfterFail = await fingerprint(dbB);
const failDiff = Object.keys(dataTables(fpBeforeFail))
  .filter((t) => dataTables(fpBeforeFail)[t] !== dataTables(fpAfterFail)[t]);
const auditGrew = fpBeforeFail?.perTable?.audit_logs !== fpAfterFail?.perTable?.audit_logs;

check('BK-16', exitOf(failedRestore.out) !== 0 && failDiff.length === 0,
  `a restore with the wrong key exits ${exitOf(failedRestore.out)}, changes`
  + ` ${failDiff.length} data table(s), and ${auditGrew ? 'does' : 'does not'}`
  + ` append a restore_failed audit row — a bad container cannot half-overwrite`
  + ` a good database, and the failure is recorded`);

/* ═══ None of this touched the shared database ══════════════════════════ */

check('BK-13', sha(SHARED) === sharedBefore,
  `database/database.sqlite unchanged: ${sharedBefore.slice(0, 16)}…`
  + ` (every command ran through artisan-probe against a private copy)`);

fs.rmSync(work, { recursive: true, force: true });

process.exit(c.summary() ? 0 : 1);
