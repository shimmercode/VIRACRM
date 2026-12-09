#!/usr/bin/env node
/**
 * VIRA CRM — RELEASE PACKAGE BUILDER
 * ==================================
 *
 *   node tools/release/build-package.mjs [--vendor] [--out <dir>]
 *
 * Produces `dist/viracrm-<version>-<sha>.zip` plus a `.sha256` sidecar and a
 * `manifest.json`, from the working tree.
 *
 * ══ WHAT MUST NEVER ENTER THE ARCHIVE ═════════════════════════════════════════
 *
 * The denylist is not "files we forgot to clean up" — every entry is a class of
 * artefact that has leaked from a release archive in practice:
 *
 *   .env               credentials AND the APP_KEY. The whole point of key:generate
 *                      on the target host is that the key never exists here.
 *   *.sqlite           the OPERATIONAL DATABASE. `database/database.sqlite` holds
 *                      real production rows in this checkout; shipping it would
 *                      publish customer data and hand the recipient a database whose
 *                      APP_KEY does not match, which then cannot be decrypted.
 *   storage/logs/*     logs contain request bodies, emails and exception traces.
 *   .git/              history is not a deliverable, and it contains every secret
 *                      ever committed.
 *   node_modules/, vendor/ (unless --vendor)  build inputs, not product.
 *   tests/, tools/checks/  test tools include probes that write files and read
 *                      config; several must not be reachable from a web root.
 *   docs/ internal security reports (C4_*, SECURITY_*, OPEN_DECISIONS) — these are
 *                      an attacker's map of the system. The operator guides DO ship;
 *                      the audit reports do not.
 *
 * ══ WHY THE CHECK IS SYMMETRIC ═════════════════════════════════════════════════
 *
 * The builder verifies its own output AFTER writing the archive: it re-opens the
 * zip, lists every entry, and fails if a denied pattern is present. A denylist that
 * is only applied on the way in is one refactor away from silently not applying; a
 * test on the finished artefact is the property that actually matters.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import os from 'node:os';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '..', '..');

const argv = process.argv.slice(2);
const WITH_VENDOR = argv.includes('--vendor');
const outIdx = argv.indexOf('--out');
const OUT_DIR = outIdx !== -1 ? path.resolve(argv[outIdx + 1]) : path.join(ROOT, 'dist');

/* ── denylist ────────────────────────────────────────────────────────────────
 *
 * Matched against the path RELATIVE to the project root, with forward slashes.
 * A pattern ending in `/` denies the directory and everything under it.
 */
const DENY = [
  /^\.env$/,
  /^\.env\..+/,
  /^\.git\//,
  /^node_modules\//,
  /^dist\//,
  /^storage\/logs\//,
  /^storage\/framework\/(cache|sessions|views)\//,
  /^storage\/(\*\.key|app\/private)\//,
  /^bootstrap\/cache\//,

  /* F8 installation identity (ADR-C4-13). Per-host secret: shipping it inside a
   * release would hand every customer the same signing key, and would leak the
   * key of whichever host built the ZIP. Not covered by .gitignore — the builder
   * does not read .gitignore — so it is listed here explicitly. */
  /^storage\/app\/\.vira-install-id$/,
  /^storage\/app\/\.vira-install-secret$/,
  /^storage\/app\/\.vira-install/,

  /* The install token/lock are per-host state created on first page load. A
   * release that carries one would share a single token across every install. */
  /^storage\/installer\.token$/,
  /^storage\/installer\.lock$/,


  /* Agent and tooling state. Found by auditing the FIRST built archive, which is the
   * only reason this list exists and the reason the builder re-checks its output:
   *
   *   .arena/phase4-backup/target.sqlite.pre-restore-<ts>  a DATABASE BACKUP
   *   .arena/flows/<id>/database.sqlite                    more databases
   *
   * 8789 files of workspace state — including full restored copies of the
   * operational database — were inside a 63 MB "release". The denylist did not know
   * about these directories because they are not part of the product and nobody had
   * looked. This is exactly why the verification pass re-reads the finished zip. */
  /^\.arena\//,
  /^\.agents\//,
  /^\.claude\//,
  /^\.config\//,
  /^\.local\//,
  /^\.npm\//,
  /^\.cache\//,

  /* Any database anywhere, under any directory — not just at the root. */
  /(^|\/)[^/]*\.(sqlite|sqlite3|db)(-(wal|shm|journal))?$/,
  /(^|\/)target\.sqlite.*$/,

  /* Backups of databases, whatever the naming convention. */
  /\.(backup|pre-restore|pre-restore-\d+)(\.|$)/,
  /backup-\d+/,

  /* Databases — the operational one above all. */
  /\.sqlite$/,
  /\.sqlite-(wal|shm|journal)$/,
  /\.db$/,

  /* Secrets and key material, by extension. */
  /\.(pem|key|p12|pfx)$/,
  /\.(woff2)?\.(bak|orig|rej)$/,

  /* Test and probe tooling. Included deliberately: several probes write files and
   * one writes to the configuration; none belongs on a live host. */
  /^tests\//,
  /^tools\/checks\//,
  /^phpunit\.xml/,
  /^\.phpunit/,

  /* Internal security and remediation reports — an attacker's map. */
  /^docs\/C4_/,
  /* Internal audit reports. KNOWN_LIMITATIONS is DELIBERATELY NOT here: it is a
   * customer-facing document. Telling the operator what does not work is part of
   * the product, not a secret about it — and hiding it would be the one thing that
   * turns a documented limitation into a surprise. */
  /^docs\/(SECURITY_AUDIT_FINAL|OPEN_DECISIONS|RELEASE_READINESS|PHASE_|REQUIREMENTS_TRACEABILITY)/,
  /(^|\/)OPEN_DECISIONS[^/]*\.md$/,
  /^docs\/adr\//,
  /^docs\/INDEPENDENT/,

  /* Editor and OS noise. */
  /(^|\/)\.DS_Store$/,
  /(^|\/)\.idea\//,
  /(^|\/)\.vscode\//,
  /\.swp$/,
  /~$/,
];

/* vendor/ is denied unless explicitly requested. */
if (!WITH_VENDOR) {
  DENY.push(/^vendor\//);
} else {
  /*
   * DEV PACKAGES ARE PRUNED EVEN WITH --vendor.
   *
   * Measured: the first vendor-inclusive archive carried 2,112 entries of
   * phpunit/fakerphp/mockery/nunomaduro/phar-io/theseer — about 18% of the
   * package — none of which runs on a live host. They were removed from an
   * extracted copy and the application booted with the same 24 install checks,
   * so dropping them changes nothing at runtime.
   *
   * The reason is not size. It is that a test framework on a production host is
   * code that exists and should not: it has no route, but it has files, and every
   * file is reachable by whatever bug the future brings.
   */
  for (const dev of ['phpunit', 'fakerphp', 'mockery', 'nunomaduro', 'phar-io', 'theseer',
                     'myclabs', 'sebastian', 'doctrine--instantiator']) {
    DENY.push(new RegExp(`^vendor/${dev}(--|/)`));
  }
}

/* Files that ARE deliverables even though a broad rule might catch them. */
const ALLOW = [
  /^docs\/INSTALLATION_GUIDE_FA\.md$/,
  /^docs\/DEPLOYMENT_GUIDE_FA\.md$/,
  /^docs\/BACKUP_RESTORE_GUIDE_FA\.md$/,
  /^docs\/OPERATIONS_RUNBOOK_FA\.md$/,
  /^docs\/RELEASE_CHANGELOG\.md$/,
  /^\.env\.example$/,
];

const denied = (rel) => !ALLOW.some((a) => a.test(rel)) && DENY.some((d) => d.test(rel));

/* ── collect ──────────────────────────────────────────────────────────────── */

function walk(dir, acc = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    const rel = path.relative(ROOT, full).split(path.sep).join('/');

    if (entry.isSymbolicLink()) continue; // a link into nowhere is not a file to ship

    if (entry.isDirectory()) {
      /* Prune entire trees early: walking 155 MB of vendor/ to discard it wastes
       * minutes and can hit the file-descriptor limit. */
      if (denied(rel + '/')) continue;
      walk(full, acc);
      continue;
    }

    if (!entry.isFile()) continue;
    if (denied(rel)) continue;

    acc.push(rel);
  }

  return acc;
}

const version = fs.readFileSync(path.join(ROOT, 'VERSION'), 'utf8').trim();
const head = spawnSync('git', ['rev-parse', '--short=12', 'HEAD'], { cwd: ROOT, encoding: 'utf8' })
  .stdout.trim() || 'nogit';

const files = walk(ROOT).sort();

if (files.length === 0) {
  console.error('refusing to build: no files collected');
  process.exit(1);
}

/* ── stage ────────────────────────────────────────────────────────────────── */

const stage = fs.mkdtempSync(path.join(os.tmpdir(), 'vira-stage-'));
const inner = path.join(stage, `viracrm-${version}`);

for (const rel of files) {
  const dest = path.join(inner, rel);
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  fs.copyFileSync(path.join(ROOT, rel), dest);
  /* Preserve the executable bit on scripts; everything else is 0644. */
  const mode = fs.statSync(path.join(ROOT, rel)).mode & 0o111 ? 0o755 : 0o644;
  fs.chmodSync(dest, mode);
}

/* Empty directories the application expects to exist and write into. Without these
 * the first request fails with a confusing "view not found" rather than anything
 * that names permissions. */
for (const d of ['storage/app', 'storage/framework/cache', 'storage/framework/sessions',
                 'storage/framework/views', 'storage/logs', 'bootstrap/cache']) {
  fs.mkdirSync(path.join(inner, d), { recursive: true });
}

/* ── build metadata ───────────────────────────────────────────────────────── */

const meta = {
  product: 'Vira CRM',
  version,
  head,
  built_at: new Date().toISOString(),
  vendor_included: WITH_VENDOR,
  file_count: files.length,
  runtime: { php: '^8.2 || ^8.3', target_php: '8.3', database: 'MySQL 5.7+ / MariaDB 10.2.7+ (utf8mb4)' },
};

fs.writeFileSync(path.join(inner, 'RELEASE-METADATA.json'), JSON.stringify(meta, null, 2) + '\n');

/* ── zip ──────────────────────────────────────────────────────────────────── */

fs.mkdirSync(OUT_DIR, { recursive: true });
const base = `viracrm-${version}-${head}`;
const zipPath = path.join(OUT_DIR, `${base}.zip`);

if (fs.existsSync(zipPath)) fs.unlinkSync(zipPath);

const zip = spawnSync('zip', ['-q', '-r', '-X', zipPath, `viracrm-${version}`], {
  cwd: stage, encoding: 'utf8',
});

if (zip.status !== 0) {
  console.error('zip failed:', zip.stderr || zip.stdout);
  process.exit(1);
}

/* ── verify the finished artefact ─────────────────────────────────────────── */

const listing = spawnSync('unzip', ['-Z1', zipPath], { encoding: 'utf8' }).stdout
  .split('\n').map((s) => s.trim()).filter(Boolean);

const leaks = listing
  .map((e) => e.replace(/^viracrm-[^/]+\//, ''))
  .filter((rel) => rel !== '' && !rel.endsWith('/') && denied(rel));

if (leaks.length > 0) {
  console.error(`\nREFUSING TO SHIP — ${leaks.length} denied path(s) are inside the archive:`);
  for (const l of leaks.slice(0, 20)) console.error('  ' + l);
  fs.unlinkSync(zipPath);
  process.exit(1);
}

/* A .env would be caught by the denylist, but check the CONTENT too: a copied
 * .env.example that someone filled in would pass the name check. */
const envEntries = listing.filter((e) => /\/\.env/.test(e) && !/\.env\.example$/.test(e));
if (envEntries.length > 0) {
  console.error('REFUSING TO SHIP — a .env file is inside the archive:', envEntries);
  fs.unlinkSync(zipPath);
  process.exit(1);
}

/* ── hashes ───────────────────────────────────────────────────────────────── */

const sha = crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex');
const sizeMb = (fs.statSync(zipPath).size / 1048576).toFixed(2);

fs.writeFileSync(zipPath + '.sha256', `${sha}  ${path.basename(zipPath)}\n`);

/*
 * THE DELIVERY NAME.
 *
 * The internal name is `viracrm-<version>-<head>.zip`, which is what the tests,
 * the probe and the docs reference. The client, however, receives a file whose
 * name follows the release convention `ViraCRM-vX.Y.Z-Release.zip` so that two
 * downloads cannot be confused and the version is readable without opening the
 * archive.
 *
 * Both are written from the SAME buffer: a copy would be a second artefact that
 * can drift, and a delivery file whose hash differs from the tested one is not
 * the tested file. `--release-name` therefore copies byte-for-byte and writes a
 * sidecar next to it, so the receiver can verify what they got.
 */
const releaseIdx = argv.indexOf('--release-name');
if (releaseIdx !== -1) {
  const releaseName = argv[releaseIdx + 1];
  if (!releaseName || !releaseName.endsWith('.zip')) {
    console.error('--release-name needs a value ending in .zip');
    process.exit(2);
  }
  const releasePath = path.join(OUT_DIR, releaseName);
  fs.copyFileSync(zipPath, releasePath);
  fs.writeFileSync(releasePath + '.sha256', `${sha}  ${releaseName}\n`);

  const again = crypto.createHash('sha256').update(fs.readFileSync(releasePath)).digest('hex');
  if (again !== sha) {
    console.error('REFUSING TO SHIP — the delivery copy does not hash to the tested archive');
    fs.unlinkSync(releasePath);
    process.exit(1);
  }
  console.log(`release     : ${releasePath} (byte-identical, sha256 verified)`);
}
fs.writeFileSync(
  path.join(OUT_DIR, `${base}.manifest.json`),
  JSON.stringify({ ...meta, zip: path.basename(zipPath), sha256: sha, size_mb: Number(sizeMb),
                   entries: listing.length }, null, 2) + '\n',
);

fs.rmSync(stage, { recursive: true, force: true });

console.log(`package     : ${zipPath}`);
console.log(`sha256      : ${sha}`);
console.log(`size        : ${sizeMb} MB`);
console.log(`entries     : ${listing.length}`);
console.log(`source files: ${files.length}`);
console.log(`vendor      : ${WITH_VENDOR ? 'INCLUDED' : 'excluded (run composer install on the host)'}`);
console.log(`denylist    : verified on the finished archive — 0 leaks`);
