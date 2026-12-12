#!/usr/bin/env node
/**
 * Cutover runbook conformance: every factual claim in docs/CUTOVER_RUNBOOK.md
 * about this application must still be true of this application.
 *
 * WHY A RUNBOOK NEEDS A TEST
 * --------------------------
 * A runbook is read at 2am by someone who cannot check it. If it names a command
 * that was renamed, an env var that was dropped, or a header the app does not
 * emit, the failure surfaces during the cutover — the worst possible moment, and
 * the one place an incorrect instruction is least likely to be questioned.
 *
 * Writing the first draft of this runbook produced exactly that class of error:
 * it told the operator to look for HSTS among the headers the APPLICATION sets.
 * The application sets seven headers and HSTS is not one of them — it belongs at
 * the TLS terminator. That kind of mistake is invisible in review and costly in
 * practice, so it is asserted mechanically here.
 *
 * WHAT IS CHECKED
 * ---------------
 *  - every artisan command the runbook tells the operator to run exists
 *  - every .env key it lists is read by config/ or bootstrap/
 *  - every security header it attributes to the application is actually set
 *  - the runbook does not claim HSTS comes from the application
 *  - the stated extension list is what the application requires
 *  - no secret value appears anywhere in the document
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const c = new Checks('cutover runbook');
const check = (id, ok, detail) => c.check(id, ok, detail);

const doc = fs.readFileSync(path.join(ROOT, 'docs/CUTOVER_RUNBOOK.md'), 'utf8');

/* ── 1. every artisan command named must exist ────────────────────────── */

const commandSignatures = new Map();

/*
 * Walk recursively, and SKIP DIRECTORIES.
 *
 * This crashed with `EISDIR: illegal operation on a directory, read` the moment
 * app/Console/Commands/Migrations/ was added: the loop read every entry as a
 * file. A checker that dies on a directory it did not expect reports nothing at
 * all — including the checks that had already passed.
 *
 * Recursive, because a command in a subdirectory is still a command, and the
 * point of this loop is to know which signatures exist.
 */
const walkCommands = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((ent) => {
  const full = path.join(dir, ent.name);
  if (ent.isDirectory()) return walkCommands(full);
  return ent.name.endsWith('.php') ? [full] : [];
});

for (const file of walkCommands(path.join(ROOT, 'app/Console/Commands'))) {
  const src = fs.readFileSync(file, 'utf8');
  const m = src.match(/\$signature\s*=\s*'([a-z0-9:_-]+)/i);
  if (m) commandSignatures.set(m[1], path.relative(ROOT, file));
}

/* Only namespaced commands (with a colon) are ours; `migrate`, `db:seed` and
 * friends belong to the framework and are not in that directory. */
const namedCommands = [...new Set(
  [...doc.matchAll(/php artisan ([a-z0-9:_-]+)/gi)]
    .map((m) => m[1])
    .filter((name) => name.includes(':')),
)];

const missingCommands = namedCommands.filter(
  (name) => !commandSignatures.has(name) && !name.startsWith('vira:'),
);

const ourCommandsMissing = namedCommands.filter(
  (name) => name.startsWith('vira:') && !commandSignatures.has(name),
);

check('RB-COMMANDS-EXIST', ourCommandsMissing.length === 0,
  `every vira:* command the runbook names is registered: `
  + `${namedCommands.filter((n) => n.startsWith('vira:')).sort().join(', ')}`
  + (ourCommandsMissing.length ? ` — MISSING: ${ourCommandsMissing.join(', ')}` : ''));

check('RB-COMMANDS-NAMED', namedCommands.length >= 4,
  `the runbook names ${namedCommands.length} artisan commands`);

/* ── 2. every env key it lists is actually read ───────────────────────── */

const configSources = ['config', 'bootstrap']
  .flatMap((dir) => fs.readdirSync(path.join(ROOT, dir))
    .filter((f) => f.endsWith('.php'))
    .map((f) => fs.readFileSync(path.join(ROOT, dir, f), 'utf8')))
  .join('\n');

const seededFromEnv = fs.readFileSync(path.join(ROOT, 'database/seeders/UserSeeder.php'), 'utf8')
  + fs.readFileSync(path.join(ROOT, 'config/vira.php'), 'utf8');

/*
 * Env keys are collected from the runbook's markdown tables: a row whose first
 * cell is a bare UPPER_CASE token. Prose mentions are not collected, so the
 * check tests what the operator is told to SET, not every passing reference.
 */
const tableKeys = [...doc.matchAll(/^\|\s*`([A-Z][A-Z0-9_]{2,})`\s*\|/gm)].map((m) => m[1]);

const unread = [...new Set(tableKeys)].filter((key) => {
  if (key.startsWith('SEED_')) return !seededFromEnv.includes(key);
  return !configSources.includes(`env('${key}'`) && !seededFromEnv.includes(key);
});

check('RB-ENV-KEYS-READ', unread.length === 0,
  unread.length === 0
    ? `all ${new Set(tableKeys).size} env keys in the runbook's tables are read by config/, bootstrap/ or the seeder`
    : `env keys the runbook tells the operator to set but nothing reads: ${unread.join(', ')}`);

/* ── 3. header attribution ────────────────────────────────────────────── */

const headerSrc = fs.readFileSync(path.join(ROOT, 'app/Http/Middleware/SecurityHeaders.php'), 'utf8');
const appHeaders = [...headerSrc.matchAll(/headers->set\(\s*'([A-Za-z-]+)'/g)].map((m) => m[1]);

check('RB-APP-HEADERS', appHeaders.length >= 6,
  `the application sets ${appHeaders.length} headers: ${appHeaders.join(', ')}`);

/*
 * HSTS IS SET BY BOTH LAYERS, AND THE CHECK NOW SAYS SO.
 *
 * It used to assert that the application does NOT set HSTS — that was true until
 * REQ-10.05 closed, and it pinned the attribution so a doc could not claim the
 * wrong layer was responsible. The application now sends it on secure requests,
 * which is a different situation that needs a different assertion, not no
 * assertion: the danger has moved from "the app claims credit for nginx's job"
 * to "someone reads 'the app sends HSTS' and skips the nginx redirect".
 *
 * So both halves are still required, for their own reasons:
 *   - the runbook must still tell the operator to add the nginx header, because
 *     max-age starts at the first response that carries it and any http path
 *     still open is unprotected until then;
 *   - the application must set it CONDITIONALLY, so a LAN install on plain HTTP
 *     is not pinned to https for a year with no way back.
 */
const appSetsHsts = appHeaders.includes('Strict-Transport-Security');
const appGatesOnSecure = /isSecure\(\)/.test(headerSrc);

check('RB-HSTS-CORRECTLY-ATTRIBUTED',
  appSetsHsts && appGatesOnSecure && /add_header Strict-Transport-Security/.test(doc),
  `HSTS is set by the application on secure requests only (isSecure gate: ${appGatesOnSecure}) `
  + `AND the runbook still instructs nginx to add it (${/add_header Strict-Transport-Security/.test(doc)}) `
  + '— the header alone does not replace the http→https redirect, and an unconditional '
  + 'app header would pin a plain-HTTP LAN install');

/* ── 4. the runbook must not claim things it cannot ───────────────────── */

check('RB-OPEN-GATES-STATED',
  /composer\.lock/.test(doc) && /REQ-12\.07/.test(doc) && /BLOCKED/.test(doc),
  'the runbook states its three open gates (composer.lock, MySQL backup, cron/REQ-12.07) '
  + 'and marks them BLOCKED rather than presenting them as done');

check('RB-READINESS-VERDICT',
  /NOT PRODUCTION READY/.test(doc),
  'the runbook keeps the readiness verdict at NOT PRODUCTION READY');

check('RB-NO-CRON-CLAIM',
  /no scheduler entry for `vira:backup`/.test(doc) && /routes\/console\.php/.test(doc),
  'it states plainly that the application schedules no backup — a crontab line the operator '
  + 'must add, not a verified feature');

/* ── 5. no secrets in the document ────────────────────────────────────── */

const leakPatterns = [
  /\bAPP_KEY=base64:[A-Za-z0-9+/=]{20,}/,
  /\bVIRA_BACKUP_KEY=[A-Za-z0-9+/=]{40,}/,
  /\bVIRA_CREDENTIAL_KEY=[A-Za-z0-9+/=]{40,}/,
  /\bDB_PASSWORD=(?!⟨)[^\s`|]{6,}/,
];

const leaks = leakPatterns.filter((re) => re.test(doc));

check('RB-NO-SECRETS', leaks.length === 0,
  leaks.length === 0
    ? 'no key or password value appears — every secret is a ⟨placeholder⟩ or an instruction to generate'
    : `${leaks.length} pattern(s) matched a real-looking secret`);

check('RB-PLACEHOLDERS',
  (doc.match(/⟨[^⟩]+⟩/g) ?? []).length >= 5,
  'host-specific values are written as ⟨placeholders⟩ so they cannot be copy-pasted by mistake');

/* ── 6. the restore warning is present and correct ────────────────────── */

check('RB-NO-PROD-RESTORE',
  /Never test a restore against the production database/.test(doc),
  'it warns against restoring over production, which is the single most destructive '
  + 'mistake available during a cutover');

/* ── 7. REQ-15.05: the .env rules that keep secrets out of the repo ───── *
 *
 * «تمام تنظیمات محیط/دیتابیس/کلیدها از .env؛ .env خارج از وب و Git؛ فایل
 * نمونه بدون مقدار محرمانه.»
 *
 * The first clause is asserted further up (every key the runbook lists is
 * read by config/ or bootstrap/). These three cover the rest, and they are
 * the kind of rule a single careless `git add -f` or a pasted key into
 * .env.example would break silently: nothing in the application would stop
 * working, and the secret would be in the repository forever.
 */

const gitignore = fs.readFileSync(path.join(ROOT, '.gitignore'), 'utf8');
const ignoresEnv = gitignore.split('\n').some((line) => {
  const t = line.trim();
  return t === '.env' || t === '/.env' || t === '.env*' || t === '/.env*';
});

check('RB-ENV-IGNORED', ignoresEnv,
  ignoresEnv
    ? '.gitignore excludes .env'
    : '.gitignore does not exclude .env — one `git add .` would commit the secrets');

// Ignored is not the same as untracked: a file can be both ignored and
// already in the index, and then the ignore rule does nothing.
const tracked = spawnSync('git', ['ls-files', '--error-unmatch', '.env'], { cwd: ROOT, encoding: 'utf8' });
const envTracked = tracked.status === 0;

check('RB-ENV-UNTRACKED', !envTracked,
  envTracked
    ? '.env is tracked by git — the ignore rule is inert for an already-committed file'
    : '.env is not tracked by git');

// The example file must carry keys but no usable values.
const examplePath = path.join(ROOT, '.env.example');
let exampleIssue = '';

if (! fs.existsSync(examplePath)) {
  exampleIssue = '.env.example is missing';
} else {
  const example = fs.readFileSync(examplePath, 'utf8');
  const assigns = example.split('\n')
    .filter((line) => /^[A-Z][A-Z0-9_]*=/.test(line.trim()))
    .map((line) => line.trim());

  if (assigns.length < 20) {
    exampleIssue = `.env.example documents only ${assigns.length} keys`;
  }

  // A value that looks generated rather than placeholder-ish is the failure
  // this is looking for: a base64/hex blob, or a long random-looking string.
  const suspicious = assigns.filter((line) => {
    const value = line.slice(line.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '');
    if (value === '' || /^\$\{/.test(value)) return false;
    if (/^(placeholder|change-?me|generate|your-|example|todo)/i.test(value)) return false;
    if (/^[A-Za-z0-9+/=]{40,}$/.test(value)) return true;
    if (/^[0-9a-f]{32,}$/i.test(value)) return true;
    return false;
  });

  if (suspicious.length) {
    exampleIssue = `${suspicious.length} key(s) in .env.example look like real secrets: `
      + suspicious.map((l) => l.split('=')[0]).slice(0, 3).join(', ');
  }
}

check('RB-ENV-EXAMPLE-CLEAN', exampleIssue === '',
  exampleIssue === '' ? '.env.example carries keys with no usable secret values' : exampleIssue);

/* ── 8. REQ-15.04: the application reports a version ──────────────────── *
 *
 * «شماره نسخه» was the one clause of REQ-15.04 with nothing behind it: the
 * CHANGELOG is narrative, migrations are dated, and the upgrade path is
 * covered by migration-safety, but the application could not say which
 * build it was. A version nobody can read is a version nobody keeps
 * current, so this asserts the whole chain rather than the file alone.
 */

const versionFile = path.join(ROOT, 'VERSION');

check('RB-VERSION-FILE',
  fs.existsSync(versionFile) && /^\d+\.\d+\.\d+$/.test(fs.readFileSync(versionFile, 'utf8').trim()),
  fs.existsSync(versionFile)
    ? `VERSION reads ${fs.readFileSync(versionFile, 'utf8').trim()}`
    : 'VERSION file is missing (REQ-15.04 شماره نسخه)');

// Config must actually read that file, not redefine it — two constants is how
// a version drifts from its own release.
const appConfig = fs.readFileSync(path.join(ROOT, 'config/app.php'), 'utf8');

check('RB-VERSION-FROM-FILE',
  /base_path\('VERSION'\)/.test(appConfig),
  /base_path\('VERSION'\)/.test(appConfig)
    ? "config('app.version') reads the VERSION file at base_path"
    : "config/app.php does not read VERSION — the number would be a second, drifting copy");

// And it has to reach a human: a value only a developer can read is not a
// release identifier.
const layout = fs.readFileSync(path.join(ROOT, 'resources/views/layouts/app.blade.php'), 'utf8');

check('RB-VERSION-VISIBLE',
  /config\('app\.version'\)/.test(layout) && /v-version/.test(layout),
  /config\('app\.version'\)/.test(layout)
    ? 'the layout prints config(\'app.version\') so an operator can see the build'
    : 'the version never reaches a page, so support cannot identify a build');

// CHANGELOG must exist — REQ-15.04 names it explicitly.
const changelog = path.join(ROOT, 'docs/CHANGELOG.md');

check('RB-CHANGELOG', fs.existsSync(changelog),
  fs.existsSync(changelog) ? 'docs/CHANGELOG.md is present' : 'docs/CHANGELOG.md is missing (REQ-15.04)');

process.exit(c.summary() ? 0 : 1);
