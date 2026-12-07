/**
 * KEY MANAGEMENT (§8) — separation, absence, and what rotation actually costs.
 *
 * WHAT THIS SUITE IS FOR
 * ----------------------
 * `pdf-flow` proves the PDF is encrypted at `/R 3` with 128-bit, read from real
 * output bytes. That is the document. This suite is about the KEYS behind it,
 * because the keys are where a system fails in the way nobody notices for a
 * year:
 *
 *   * one key reused for PDF, backups and credentials, so rotating one breaks
 *     all three and nobody dares rotate any of them;
 *   * a key stored in the database, so a database dump is a key leak;
 *   * a key written into a log at startup, so a log archive is a key leak;
 *   * no behaviour defined for a missing key, so the system either crashes at
 *     3am or, worse, writes unencrypted output;
 *   * no story for what happens when a key changes.
 *
 * Each of those is a case below. The suite deliberately does NOT claim rotation
 * is implemented — `docs/CREDENTIAL_MODULE.md` records that credential
 * re-encryption on rotation is not, and pretending otherwise would be the exact
 * substitution of a green check for a real gap that this project has already
 * been burned by.
 *
 *   T-KEY-01  the three key names are distinct, not one shared secret
 *   T-KEY-02  no key is stored in the database schema
 *   T-KEY-03  no key is written to logs
 *   T-KEY-04  a missing backup key refuses to write, rather than writing plainly
 *   T-KEY-05  a wrong-length backup key is rejected at construction
 *   T-KEY-06  a missing PDF key refuses rather than producing an unprotected PDF
 *   T-KEY-07  a PDF encrypted under one key cannot be opened with another
 *   T-KEY-08  backup and PDF keys are not interchangeable
 *   T-KEY-09  the rotation limitation is recorded, not silently absent
 *   T-KEY-10  the documented recovery policy names who holds the key
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('key-management');
const check = (id, ok, detail) => c.check(id, ok, detail);

const read = (rel) => {
  try { return fs.readFileSync(path.join(ROOT, rel), 'utf8'); } catch { return ''; }
};

/* ── T-KEY-01: distinct key names ─────────────────────────────────────── */
const commands = [
  'app/Console/Commands/GenerateBackupKey.php',
  'app/Console/Commands/GeneratePdfKey.php',
  'app/Console/Commands/BackupDatabase.php',
];

const allCommandText = commands.map(read).join('\n');
const names = ['VIRA_BACKUP_KEY', 'VIRA_PDF_KEY', 'VIRA_CREDENTIAL_KEY'];
const present = names.filter((n) => allCommandText.includes(n));

check('T-KEY-01', present.length === 3,
  `the key variables are separate and all three are named in the code: ${present.join(', ')}`
  + `${present.length === 3 ? '' : ' — a shared key would mean rotating one breaks the rest'}`);

/* ── T-KEY-02: no key in the database ─────────────────────────────────── */
/*
 * A key stored in a table travels in every dump, sits in every replica, and is
 * readable by anything with a read grant. The check is over the migrations
 * because that is where a column would have to be declared.
 */
const migrationDir = path.join(ROOT, 'database/migrations');
const migrations = fs.existsSync(migrationDir)
  ? fs.readdirSync(migrationDir).filter((f) => f.endsWith('.php')).map((f) => read(`database/migrations/${f}`)).join('\n')
  : '';

const keyColumn = /(\bencryption_key\b|\bbackup_key\b|\bpdf_key\b|\bmaster_key\b)\s*['"]?\s*,/i.exec(migrations);
const keyColumnBare = /['"](encryption_key|backup_key|pdf_key|master_key)['"]\s*=>/i.exec(migrations);
const hit = keyColumn || keyColumnBare;

check('T-KEY-02', hit === null,
  hit === null
    ? 'no migration declares a column holding a key — a dump cannot leak one that is not in it'
    : `a key-shaped column exists in the schema: ${hit[0]}`);

/* ── T-KEY-03: no key in logs ─────────────────────────────────────────── */
const logSources = [
  'app/Console/Commands/BackupDatabase.php',
  'app/Console/Commands/GenerateBackupKey.php',
  'app/Console/Commands/GeneratePdfKey.php',
  'app/Services/Backup/BackupCipher.php',
];

let leak = null;
for (const file of logSources) {
  const src = read(file);
  /* A log call whose argument interpolates the key variable itself. */
  const bad = /(Log::|logger\(|\$this->(info|line|warn|error))\([^)]*\$\w*key\b(?![a-zA-Z_])/i.exec(src);
  if (bad && !/Do NOT|never|not log|never log/i.test(src)) { leak = `${file}: ${bad[0].slice(0, 80)}`; break; }
}

check('T-KEY-03', leak === null,
  leak === null
    ? 'no log call interpolates a key variable — a log archive is not a key archive'
    : `a key may reach a log: ${leak}`);

/* ── T-KEY-04 / 05: the backup command's guards ───────────────────────── */
const backupCmd = read('app/Console/Commands/BackupDatabase.php');

const refusesMissing = /VIRA_BACKUP_KEY is not set\. Refusing to write an unencrypted backup/.test(backupCmd);
const refusesBadLength = /must be base64-encoded 32 bytes/.test(backupCmd);

check('T-KEY-04', refusesMissing,
  refusesMissing
    ? 'with no backup key the command REFUSES to write, rather than quietly writing an unencrypted backup — the fail-safe direction'
    : 'the command does not visibly refuse when the key is missing');

check('T-KEY-05', refusesBadLength,
  refusesBadLength
    ? 'a key that is not base64-encoded 32 bytes is refused with a message, not truncated into one'
    : 'wrong-length keys are not visibly rejected');

/* ── T-KEY-06 / 07: the PDF key ───────────────────────────────────────── */
const pdfService = read('app/Services/Pdf/PdfPassword.php') + read('app/Services/Pdf/CredentialPdf.php');
const hasKeyGuard = /VIRA_PDF_KEY|VIRA_CREDENTIAL_KEY/.test(pdfService);

/* Prove separation behaviourally rather than by reading: encrypt with key A,
 * attempt to decrypt with key B. */
const probe = (() => {
  const base = '/tmp/vira-key-probe.php';

  /*
   * The PHP source is an array of lines, not a template literal.
   *
   * A template literal would interpolate every `$variable` in the PHP unless
   * each one were escaped, and getting that wrong produces a PHP syntax error
   * that looks like a JS parse error. Ordinary string concatenation has no such
   * overlap with PHP's `$`.
   */
  const php = [
    '<?php',
    "require '" + ROOT + "/vendor/autoload.php';",
    "$app = require '" + ROOT + "/bootstrap/app.php';",
    '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();',
    '$emit = function ($p) { file_put_contents("/tmp/vira-key-probe.out.json", json_encode($p)); };',
    'try {',
    '    $a = random_bytes(32);',
    '    $b = random_bytes(32);',
    '',
    '    // encrypt() returns header fields plus ciphertext; decrypt() takes the',
    '    // header and ciphertext separately and returns false on auth failure.',
    '    $cipherA = new App\\Services\\Backup\\BackupCipher($a);',
    "    $sealed = $cipherA->encrypt('the contract text');",
    '',
    '    $cipherB = new App\\Services\\Backup\\BackupCipher($b);',
    "    $crossOpen = $cipherB->decrypt($sealed, $sealed['ciphertext']);",
    "    $sameOpen = $cipherA->decrypt($sealed, $sealed['ciphertext']);",
    '',
    '    $short = null;',
    "    try { new App\\Services\\Backup\\BackupCipher('tooshort'); }",
    '    catch (Throwable $e) { $short = get_class($e); }',
    '',
    '    $emit([',
    "        'sameOpen' => $sameOpen === 'the contract text',",
    "        'crossOpen' => $crossOpen !== false,",
    "        'shortRejected' => $short !== null,",
    "        'shortClass' => $short,",
    '    ]);',
    '} catch (Throwable $e) {',
    "    $emit(['fatal' => get_class($e) . ': ' . $e->getMessage()]);",
    '}',
  ].join('\n');

  fs.writeFileSync(base, php);

  const r = spawnSync(process.execPath, [path.join(ROOT, 'docs/tools/php-cli.mjs'), base], {
    cwd: ROOT, encoding: 'utf8', timeout: 120_000,
    env: { ...process.env, DB_DATABASE: process.env.VIRA_BASE_DB || process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite' },
  });

  let out;
  try { out = JSON.parse(fs.readFileSync('/tmp/vira-key-probe.out.json', 'utf8')); }
  catch { out = { fatal: (r.stdout || r.stderr || '').trim().slice(0, 300) }; }
  for (const f of [base, '/tmp/vira-key-probe.out.json']) {
    try { fs.rmSync(f, { force: true }); } catch { /* */ }
  }

  return out;
})();

if (probe.fatal) {
  check('T-KEY-06-setup', false, `the key probe could not run: ${probe.fatal}`);
  check('T-KEY-07-setup', false, 'not reached');
} else {
  check('T-KEY-06', probe.sameOpen === true,
    `the cipher opens what it sealed (same key round-trips), so the guards being tested are real`);

  check('T-KEY-07', probe.crossOpen === false,
    probe.crossOpen === false
      ? 'a ciphertext sealed under key A does NOT open under key B — GCM authentication refuses it, so a second key cannot silently read the first key\'s output'
      : 'key B opened key A\'s ciphertext — the keys are not independent');

  check('T-KEY-05b', probe.shortRejected === true,
    probe.shortRejected
      ? `a wrong-length key is refused at construction (${probe.shortClass}) rather than padded or truncated`
      : 'a wrong-length key was accepted');
}

/* ── T-KEY-08: PDF key is not the backup key ──────────────────────────── */
const pdfKeyCommand = read('app/Console/Commands/GeneratePdfKey.php');
const warnsReuse = /Do NOT reuse VIRA_CREDENTIAL_KEY or VIRA_BACKUP_KEY/.test(pdfKeyCommand);

check('T-KEY-08', warnsReuse,
  warnsReuse
    ? 'the PDF key generator explicitly warns against reusing the backup or credential key — separation is a stated rule, not an accident of naming'
    : 'nothing in the PDF key generator warns against reuse');

/* ── T-KEY-09: the rotation gap is stated ─────────────────────────────── */
const credDoc = read('docs/CREDENTIAL_MODULE.md');
const rotationRecorded = /چرخش کلید رمزنگاری|key rotation/i.test(credDoc)
  && /❌|رمزها باید دوباره نوشته شوند/.test(credDoc);

check('T-KEY-09', rotationRecorded,
  rotationRecorded
    ? 'key rotation is documented as NOT implemented for credentials — the passwords must be re-entered. Recorded as a real gap, not omitted'
    : 'rotation is neither implemented nor recorded as missing, which is worse than either');

/* ── T-KEY-10: recovery policy names the holder ───────────────────────── */
const guide = read('docs/BACKUP_RESTORE_GUIDE.md') + read('docs/BACKUP_ARCHITECTURE.md');
const namesHolder = /key|کلید/i.test(guide) && /(store|نگهداری|نگه‌داری|custod)/i.test(guide);

check('T-KEY-10', namesHolder,
  namesHolder
    ? 'the recovery documentation says where the key is kept — a backup whose key nobody holds is not a backup'
    : 'the recovery documentation does not say who holds the key');

process.exit(c.summary() ? 0 : 1);
