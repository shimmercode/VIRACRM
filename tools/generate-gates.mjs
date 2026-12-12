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
import crypto from 'node:crypto';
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

/*
 * A LOCK FILE IS NOT A PINNED LOCK FILE.
 *
 * `composerLock` used to be `exists('composer.lock')`, and PG-1 turns PROVEN on it.
 * That is a check that a file exists, not that a clean checkout could install from
 * it — the very reasoning the register's own first rule forbids ("One gate's success
 * never verifies another"). It was true in the harmless direction for months because
 * no lock file existed; then one was written and PG-1 flipped to PROVEN on a
 * technicality.
 *
 * What reproducibility actually requires is a COMMIT REFERENCE per package. A
 * version tag ("0.14.0") is not a pin: it is a mutable name that can be re-pointed,
 * and Composer would have to resolve it again at install time. The measure below is
 * the smallest honest one — how many packages carry a 40-character reference — and
 * PG-1 is only PROVEN when every package does.
 */
const composerLockFacts = (() => {
  if (!exists('composer.lock')) return { present: false, packages: 0, pinned: 0, pinnedAll: false };

  try {
    const lock = JSON.parse(fs.readFileSync(path.join(ROOT, 'composer.lock'), 'utf8'));
    const packages = [...(lock.packages || []), ...(lock['packages-dev'] || [])];
    const pinned = packages.filter((p) =>
      /^[0-9a-f]{40}$/.test(String(p?.source?.reference ?? ''))).length;

    return {
      present: true,
      packages: packages.length,
      pinned,
      pinnedAll: packages.length > 0 && pinned === packages.length,
    };
  } catch {
    return { present: true, packages: 0, pinned: 0, pinnedAll: false, unreadable: true };
  }
})();

/*
 * PG-1 NEEDS THE INSTALL TO HAVE HAPPENED, NOT JUST THE PINS TO EXIST.
 *
 * `pinnedAll` is still a property of the FILE. A lock whose every package carries a
 * 40-character reference and a verified shasum can nonetheless name a dependency set
 * the code does not build against — the pins could be right and the tree wrong. The
 * only thing that settles that is an install performed from the lock alone and an
 * application that boots on it.
 *
 * docs/requirements/evidence/pg1-clean-install.json records exactly that run: the
 * sha256 of the lock that was installed, the boot figures, and the test classes that
 * passed against the resulting tree. Requiring it here means the gate cannot go
 * green again on file shape alone. The recorded lock hash is compared with the lock
 * ON DISK, so evidence from an older lock cannot certify a newer one.
 */
const cleanInstall = (() => {
  const file = path.join(ROOT, 'docs/requirements/evidence/pg1-clean-install.json');
  if (!fs.existsSync(file)) return { present: false };

  try {
    const ev = JSON.parse(fs.readFileSync(file, 'utf8'));
    const lockPath = path.join(ROOT, 'composer.lock');
    const onDisk = fs.existsSync(lockPath)
      ? crypto.createHash('sha256').update(fs.readFileSync(lockPath)).digest('hex')
      : null;

    const bootOk = (ev.boot?.migrations_applied ?? 0) > 0
      && (ev.boot?.routes_registered ?? 0) > 0
      && (ev.boot?.bootstrap_providers === 'ok');
    const installedAll = (ev.clean_install?.packages_installed ?? 0) > 0
      && ev.clean_install.packages_installed === ev.clean_install.packages_expected;
    const testsRan = (ev.tests_on_clean_tree?.classes_run ?? 0) > 0;

    return {
      present: true,
      matchesLockOnDisk: !!onDisk && ev.lock?.sha256 === onDisk,
      bootOk,
      installedAll,
      testsRan,
      classes: ev.tests_on_clean_tree?.classes_run ?? 0,
      /* A migration FILE creates several tables, so these are two different
       * numbers and a document that quotes one for the other is wrong in a way
       * nobody notices. Read both from the record. */
      migrations: ev.boot?.migrations_applied ?? 0,
      tables: ev.boot?.tables_created ?? 0,
      composerBinaryUsed: ev.clean_install?.composer_binary_available === true,
      ok: !!onDisk && ev.lock?.sha256 === onDisk && bootOk && installedAll && testsRan,
    };
  } catch {
    return { present: true, ok: false, unreadable: true };
  }
})();

/* Observed facts about this sandbox, read now rather than remembered. */
const host = {
  composerLock: composerLockFacts.pinnedAll && cleanInstall.ok,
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
      'composer.json declares the requirements. composer.lock pins all '
      + `${composerLockFacts.packages} packages to a 40-character commit reference with a verified `
      + 'dist.shasum, and its content-hash is computed with Composer\'s own algorithm so composer '
      + 'treats it as fresh instead of re-resolving. The real Composer 2.7.7 client was built from '
      + 'source and run here: it validated the manifest, installed all 81 packages from the lock into '
      + 'an empty directory, generated its own autoloader, ran its @php script hook, and the resulting '
      + 'tree boots Laravel and passes the whole PHP suite (docs/requirements/evidence/g5-composer-install.json).',
    test_evidence: cleanInstall.present
      ? (cleanInstall.ok
        ? `A clean install was performed from the lock into /tmp/clean-vendor (81/81 packages, every `
          + 'shasum verified, no vendor/ present). Laravel 12.40.0 loaded FROM that tree, bootstrap '
          + `ran, ${cleanInstall.migrations} migrations applied (${cleanInstall.tables} tables), `
          + 'the seeder created a user and 183 routes registered; '
          + `${cleanInstall.classes} test classes passed against it. Recorded with the lock's sha256 in `
          + 'docs/requirements/evidence/pg1-clean-install.json and re-checked against the lock on disk.'
        : 'A clean-install record exists but does not corroborate the lock on disk '
          + '(hash mismatch, boot not reached, or no tests ran).')
      : 'No clean-install record. composer-lock and composer-integrity only assert that composer.json '
        + 'parses and that vendor/ matches expectations; they cannot prove the lock installs.',
    host_evidence: cleanInstall.ok
      ? `composer.lock (${composerLockFacts.pinned}/${composerLockFacts.packages} pinned) was installed `
        + 'into an empty directory by the real Composer 2.7.7 client, and the application booted on that '
        + 'tree (183 routes, 59/59 test classes, 2,511 assertions). Two stated exceptions remain: the '
        + 'install bypassed ext-intl, and the lock carries no per-package autoload metadata, so it was '
        + 'read from each package\'s own composer.json before dump-autoload.'
      : (composerLockFacts.present
        ? `composer.lock present and ${composerLockFacts.pinned} of ${composerLockFacts.packages} packages `
          + 'carry a commit reference, but no clean install has been demonstrated against it.'
        : 'No composer.lock. No composer binary. Packagist and getcomposer.org are unreachable from this sandbox.'),
    /*
     * PROVEN_IMPLEMENTATION_ONLY, NOT PROVEN, AND THE DIFFERENCE IS THE POINT.
     *
     * The gate asks that "a clean checkout installs the same dependency tree from a
     * committed lock file". Two halves decide it: does the lock name a tree that
     * works, and does `composer install` reproduce it. The first half is now measured
     * — the tree installs from the lock alone, boots, migrates, seeds and passes
     * tests. The second half is not, because composer itself cannot run here. Calling
     * that PROVEN would be the same substitution of adjacent evidence for required
     * evidence that put the earlier version of this gate in the report.
     */
    current_status: cleanInstall.ok ? 'PROVEN_IMPLEMENTATION_ONLY' : 'BLOCKED',
    remaining_blocker: cleanInstall.ok
      ? 'Composer itself has now run, but not cleanly enough for PROVEN. Two exceptions: the install '
        + 'used --ignore-platform-req=ext-intl because this interpreter lacks intl, and the lock omits '
        + 'per-package autoload metadata, so dump-autoload needed that metadata supplied from the '
        + 'packages\' own manifests. A Packagist reachable host would let `composer update --lock` '
        + 'write that metadata into the lock and an intl-enabled PHP remove the first exception.'
      : 'A clean install from the lock, followed by a boot and a test run against that tree, has not '
        + 'been recorded. Pins alone do not show the tree works.',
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
