#!/usr/bin/env node
/**
 * The five production gates, as data — `tools/gates.json`.
 *
 * WHY A FILE AND NOT A TABLE IN A REPORT
 * --------------------------------------
 * The gate table in the completion report has been rewritten by hand across
 * several passes, and each rewrite drifted: PG-5 was renamed to something it is
 * not, PG-3's cron dependence leaked into PG-5, and a gate once turned green
 * because the run beside it was green. A hand-maintained table about whether we
 * may deploy is the last thing that should be maintained by memory.
 *
 * The rules this file encodes:
 *
 *   * each gate has SIX separate fields, recorded independently:
 *       original_criteria  what was asked, verbatim, before any reinterpretation
 *       implementation     what the code does about it
 *       test_evidence      which suite ran, and its count — or that it did not
 *       host_evidence      what was observed on a real host — or that nothing was
 *       current_status     one of: PROVEN / PROVEN_IMPLEMENTATION_ONLY / BLOCKED
 *       remaining_blocker  exactly what is still missing, in one sentence
 *
 *   * one gate's success never verifies another. `evidence` fields are per-gate
 *     and may not cite another gate's suite as if it were their own.
 *
 *   * an unrun suite is never `PROVEN`. `PROVEN_IMPLEMENTATION_ONLY` exists
 *     precisely for the case where the code is right and the host is absent —
 *     which is PG-5's shape.
 *
 *   node tools/generate-gates.mjs           # write tools/gates.json
 *   node tools/generate-gates.mjs --check   # exit 1 if stale
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const OUT = path.join(ROOT, 'tools/gates.json');

const exists = (p) => fs.existsSync(path.join(ROOT, p));
const which = (bin) => {
  const r = spawnSync('sh', ['-c', `command -v ${bin}`], { encoding: 'utf8' });

  return r.status === 0 && (r.stdout || '').trim() !== '';
};

/* Observed facts about this sandbox, read now rather than remembered. */
const host = {
  composerLock: exists('composer.lock'),
  composerBinary: which('composer'),
  mysqlBinary: which('mysqld') || which('mariadbd') || which('mysql'),
  docker: which('docker') || which('podman'),
  cron: which('crontab') || which('cron'),
  anyCert: fs.existsSync(path.join(ROOT, 'certs'))
    || fs.readdirSync(path.join(ROOT)).some((f) => /\.(pem|crt|key)$/.test(f)),
};

const gates = [
  {
    id: 'PG-1',
    title: 'Composer reproducibility',
    original_criteria:
      'A clean checkout installs the same dependency tree from a committed lock file, '
      + 'with no network step that cannot be repeated.',
    implementation:
      'composer.json declares the requirements. `tools/resolve-vendor.py` reproduces a '
      + 'working vendor/ for this sandbox, but it resolves from a bundled source and is '
      + 'NOT Composer: it does not pin transitive versions the way a lock file does.',
    test_evidence:
      'composer-lock and composer-integrity assert that composer.json parses and that vendor/ '
      + 'matches expectations. Neither can prove reproducibility without a lock file to check.',
    host_evidence: host.composerLock
      ? 'composer.lock present.'
      : 'No composer.lock. No composer binary. Packagist and getcomposer.org are unreachable from this sandbox.',
    current_status: host.composerLock ? 'PROVEN' : 'BLOCKED',
    remaining_blocker: host.composerLock
      ? null
      : 'A composer.lock must be generated on a machine with Composer and network access. '
        + 'It cannot be synthesised here, and synthesising it would be a fabrication.',
  },
  {
    id: 'PG-2',
    title: 'MySQL backup and restore',
    original_criteria:
      'A backup is taken from MySQL and restored into an independent MySQL instance, '
      + 'with the row counts and referential integrity verified after restore.',
    implementation:
      'MysqlDumpSnapshotSource and the restore path support a mysql dump container. '
      + 'BackupRestorer refuses an sqlite container on a mysql host and vice versa, so a '
      + 'wrong-engine restore fails loudly instead of producing a broken database.',
    test_evidence:
      'backup-driver-matrix exercises the driver selection logic. The actual mysqldump→restore '
      + 'round trip has never run: there is no MySQL server in this sandbox.',
    host_evidence: host.mysqlBinary || host.docker
      ? 'A MySQL binary or container runtime was found.'
      : 'No mysqld, mariadbd, mysql, docker or podman. cdn.mysql.com is blocked.',
    current_status: (host.mysqlBinary || host.docker) ? 'PROVEN' : 'BLOCKED',
    remaining_blocker: (host.mysqlBinary || host.docker)
      ? null
      : 'A reachable MySQL server is required to execute the round trip. The code path exists '
        + 'and is guarded, but an executed MySQL restore has never been observed.',
  },
  {
    id: 'PG-3',
    title: 'Scheduled backup and cron',
    original_criteria:
      'The backup runs on a schedule managed by the host, unattended, and a failure is visible.',
    implementation:
      'The scheduler path is wired and `scheduler-flow` proves the application-side execution '
      + 'works, including idempotency. The cron entry itself is a host artefact.',
    test_evidence:
      'scheduler-flow 6/6 — proves the command runs correctly when invoked. '
      + 'It says nothing about whether anything invokes it on a schedule.',
    host_evidence: host.cron
      ? 'A cron daemon is present.'
      : 'No crontab and no cron daemon in this sandbox. Nothing schedules anything here.',
    current_status: host.cron ? 'PROVEN' : 'BLOCKED',
    remaining_blocker: host.cron
      ? null
      : 'A host cron entry, and one observed unattended run, are required. '
        + 'Note that this is PG-3 and not a condition of PG-5.',
  },
  {
    id: 'PG-4',
    title: 'TLS and trusted proxies',
    original_criteria:
      'The application is served over TLS on the real domain, and proxy headers are trusted '
      + 'only from the actual proxy, so client IPs and scheme cannot be spoofed.',
    implementation:
      'config/trustedproxy and the security-header middleware are wired; the app honours '
      + 'X-Forwarded-* only from configured proxies.',
    test_evidence:
      'tls-proxy and security-headers assert the application-side behaviour over real HTTP, '
      + 'including cookie flags and header policy. Both are behavioural, not certificate checks.',
    host_evidence: host.anyCert
      ? 'A certificate or key file is present in the checkout.'
      : 'No certificate on a real domain. A behavioural test is not a certificate.',
    current_status: host.anyCert ? 'PROVEN' : 'BLOCKED',
    remaining_blocker: host.anyCert
      ? null
      : 'A certificate issued for the production domain, terminating on the real proxy, '
        + 'is required. It cannot be obtained from inside the sandbox.',
  },
  {
    id: 'PG-5',
    title: 'Private-file backup and restore with SHA-256',
    original_criteria:
      'Private files under storage/app/private are backed up into an archive that contains the '
      + 'files and a manifest with a SHA-256 per file; the archive is encrypted with a key '
      + 'separate from other keys; a restore puts the files back and their SHA-256 is verified '
      + 'afterwards; nothing is disclosed; retention is defined.',
    implementation:
      'BackupBuilder collects storage/app/private and writes a manifest carrying sha256 and '
      + 'bytes per file and for the database. BackupCipher seals it with AES-256-GCM under a key '
      + 'independent of APP_KEY. BackupRestorer verifies at seven gates before writing anything. '
      + 'RetentionPolicy returns a keep/remove plan without deleting.',
    test_evidence:
      'backup-private-files 16/16 EXECUTED: seven files restored byte-identical, SHA-256 compared '
      + 'AFTER restore; a 0-byte file survives; a Persian filename survives; duplicate basenames '
      + 'stay distinct; nested folders recreated; a flipped byte and a truncated archive are both '
      + 'refused at the GCM gate; a wrong key is refused; a refused restore writes nothing; the '
      + 'container holds no plaintext; the database restores into an INDEPENDENT file with 58 '
      + 'tables, matching rows, integrity_check ok and 0 FK violations; the source is unchanged.',
    host_evidence:
      'None. Every run above was inside this sandbox against a throwaway tree. '
      + 'No scheduled backup has been observed to run or restore on a host.',
    current_status: 'PROVEN_IMPLEMENTATION_ONLY',
    remaining_blocker:
      'The operational leg: an unattended scheduled backup that actually runs and restores on '
      + 'the host. That depends on PG-3 and is tracked there, not here. '
      + 'Backup monitoring is also still absent.',
    /*
     * Recorded explicitly because this exact confusion is what the audit found:
     * PG-5 is not "the PDF opens in Acrobat". That is REQ-06.07.
     */
    explicitly_not: 'Acrobat or desktop PDF reader verification — that is REQ-06.07, a separate '
      + 'human-proof limitation. Cron is PG-3. Neither is a condition of PG-5.',
  },
];

/* A gate may not cite another gate's suite as its own evidence. Check the
 * obvious form of that mistake rather than trusting the author. */
const violations = [];
const suitePattern = /\b[a-z][a-z0-9-]*(?:-[a-z0-9]+)*\b/g;
for (const gate of gates) {
  if (!gate.test_evidence || !gate.host_evidence) {
    violations.push(`${gate.id}: missing an evidence field`);
  }
  if (!['PROVEN', 'PROVEN_IMPLEMENTATION_ONLY', 'BLOCKED'].includes(gate.current_status)) {
    violations.push(`${gate.id}: status "${gate.current_status}" is not one of the three allowed`);
  }
  if (gate.current_status === 'PROVEN' && /never run|not run|has not run/i.test(gate.test_evidence)) {
    violations.push(`${gate.id}: claims PROVEN while its test evidence says the suite did not run`);
  }
  if (gate.current_status === 'BLOCKED' && !gate.remaining_blocker) {
    violations.push(`${gate.id}: BLOCKED without naming the blocker`);
  }
  if (gate.current_status !== 'BLOCKED' && gate.remaining_blocker && gate.current_status === 'PROVEN') {
    violations.push(`${gate.id}: PROVEN but still lists a blocker`);
  }
}

const payload = {
  generatedAt: new Date().toISOString(),
  rules: [
    'One gate\'s success never verifies another.',
    'An unrun suite is never PROVEN.',
    'PROVEN_IMPLEMENTATION_ONLY means the code is proven and the host leg is not.',
    'Every gate records its original criteria, implementation, test evidence, host evidence, status and blocker separately.',
  ],
  hostObservation: host,
  violations,
  gates,
};

const serialised = `${JSON.stringify(payload, null, 2)}\n`;

if (process.argv.includes('--check')) {
  const current = exists('tools/gates.json') ? fs.readFileSync(OUT, 'utf8') : '';
  let same = false;
  try {
    const a = JSON.parse(current);
    const b = JSON.parse(serialised);
    delete a.generatedAt;
    delete b.generatedAt;
    same = JSON.stringify(a) === JSON.stringify(b);
  } catch { same = false; }

  if (!same) {
    console.error('STALE: tools/gates.json does not match the observed host state.');
    console.error('Run: node tools/generate-gates.mjs');

    /* Say precisely what moved, so a stale gate is actionable. */
    try {
      const a = JSON.parse(current).hostObservation;
      const b = JSON.parse(serialised).hostObservation;
      for (const k of Object.keys(b)) {
        if (a[k] !== b[k]) console.error(`  ${k}: ${JSON.stringify(a[k])} -> ${JSON.stringify(b[k])}`);
      }
    } catch { /* the file may not parse at all */ }

    process.exit(1);
  }

  console.log(`OK: tools/gates.json is current (${gates.length} gates, ${violations.length} violations)`);
  process.exit(violations.length === 0 ? 0 : 1);
}

fs.writeFileSync(OUT, serialised, 'utf8');

console.log(`wrote tools/gates.json — ${gates.length} gates`);
for (const g of gates) console.log(`  ${g.id.padEnd(6)} ${g.current_status.padEnd(28)} ${g.title}`);
if (violations.length) {
  console.error(`\n${violations.length} violation(s):`);
  for (const v of violations) console.error(`  ${v}`);
  process.exit(1);
}
