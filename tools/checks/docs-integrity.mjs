#!/usr/bin/env node
/**
 * Documentation integrity — the mandatory documents exist, and the generated
 * ones are not stale.
 *
 * WHY THIS IS A TEST
 * ------------------
 * The directive requires fifteen documents (§20). A document set that exists on
 * the day it was written and rots afterwards is worse than none: it makes
 * confident-looking claims about a product that has moved on. Two specific
 * failure modes are guarded here:
 *
 *   1. A required document is deleted or renamed during a refactor.
 *   2. REQUIREMENTS_TRACEABILITY.md is hand-edited, or the catalogue changes
 *      and nobody regenerates — so the document claims 84 requirements while
 *      the catalogue has 90.
 *
 * The second is checked by regenerating in `--check` mode and comparing bytes.
 * That is the only reliable way to know a generated file is current.
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const results = [];
const check = (id, ok, detail) => {
  results.push({ id, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${id.padEnd(30)} ${detail}`);
};

// §20 — the fifteen mandatory documents.
const REQUIRED = [
  ['PROJECT_STATUS', 'docs/PROJECT_STATUS.md'],
  ['REQUIREMENTS_TRACEABILITY', 'docs/REQUIREMENTS_TRACEABILITY.md'],
  ['ARCHITECTURE', 'docs/ARCHITECTURE.md'],
  ['DATABASE_MAP', 'docs/DATABASE_MAP.md'],
  ['SECURITY_REVIEW', 'docs/SECURITY_REVIEW.md'],
  ['DESIGN_SYSTEM', 'docs/DESIGN_SYSTEM.md'],
  ['UI_UX_AUDIT', 'docs/UI_UX_AUDIT.md'],
  ['ACCOUNTING_DESIGN', 'docs/phase-3/ACCOUNTING_DESIGN.md'],
  ['TEST_STRATEGY', 'docs/TEST_STRATEGY.md'],
  ['REGRESSION_LOCK', 'docs/REGRESSION_LOCK.md'],
  ['HOST_COMPATIBILITY', 'docs/HOST_COMPATIBILITY.md'],
  ['DEPLOYMENT_GUIDE', 'docs/DEPLOYMENT_GUIDE.md'],
  ['BACKUP_RECOVERY', 'docs/BACKUP_RECOVERY.md'],
  ['OPEN_DECISIONS', 'docs/OPEN_DECISIONS.md'],
  ['CHANGELOG', 'docs/CHANGELOG.md'],
];

// F0 — the eighteen file-workspace documents. They are listed here for the same
// reason as the fifteen above: a document set that silently loses a file rots.
const FILE_DOCS = [
  ['FILE_RESEARCH', 'docs/FILE_COLLABORATION_RESEARCH.md'],
  ['FILE_STORAGE_ARCH', 'docs/FILE_STORAGE_ARCHITECTURE.md'],
  ['FILE_REQUIREMENTS', 'docs/FILE_WORKSPACE_REQUIREMENTS.md'],
  ['FILE_PERMISSION_MATRIX', 'docs/FILE_PERMISSION_MATRIX.md'],
  ['FILE_ERD', 'docs/FILE_WORKSPACE_ERD.md'],
  ['FILE_VERSIONING_LOCKING', 'docs/FILE_VERSIONING_AND_LOCKING.md'],
  ['WINDOWS_WEBDAV', 'docs/WINDOWS_WEBDAV_COMPATIBILITY.md'],
  ['WEBDAV_VPS_ARCH', 'docs/WEBDAV_VPS_ARCHITECTURE.md'],
  ['WEBDAV_BRIDGE', 'docs/WEBDAV_CRM_AUTHORIZATION_BRIDGE.md'],
  ['ONLINE_OFFICE', 'docs/ONLINE_OFFICE_INTEGRATION.md'],
  ['FILE_THREAT_MODEL', 'docs/FILE_SECURITY_THREAT_MODEL.md'],
  ['FILE_CAPACITY', 'docs/FILE_STORAGE_CAPACITY_PLAN.md'],
  ['FILE_TEST_PLAN', 'docs/FILE_WORKSPACE_TEST_PLAN.md'],
  ['FILE_DEPLOYMENT', 'docs/FILE_WORKSPACE_DEPLOYMENT.md'],
  ['FILE_BACKUP', 'docs/FILE_BACKUP_AND_RECOVERY.md'],
  ['FILE_OPEN_DECISIONS', 'docs/FILE_WORKSPACE_OPEN_DECISIONS.md'],
  ['FILE_ACCEPTANCE', 'docs/FILE_WORKSPACE_ACCEPTANCE_CRITERIA.md'],
  ['FILE_TRACEABILITY', 'docs/FILE_WORKSPACE_TRACEABILITY.md'],
  ['FILE_ADR', 'docs/adr/ADR-FILE-001-file-workspace-architecture.md'],
  ['FILE_DECISION_REGISTER', 'docs/FILE_WORKSPACE_DECISION_REGISTER.md'],
  ['FILE_CLIENT_PACK', 'docs/FILE_WORKSPACE_CLIENT_DECISION_PACK.md'],
  ['FILE_ORG_MODEL', 'docs/FILE_ORGANIZATIONAL_MODEL.md'],
  ['FILE_ADR_EVIDENCE', 'docs/FILE_WORKSPACE_ADR_EVIDENCE.md'],
  ['FILE_DECISION_MATRIX', 'docs/FILE_WORKSPACE_DECISION_MATRIX.md'],
  ['FILE_POC_STATUS', 'docs/FILE_WORKSPACE_POC_STATUS.md'],
  ['FILE_ORG_GUARD', 'docs/FILE_ORGANIZATIONAL_MODEL_GUARD.md'],
];
REQUIRED.push(...FILE_DOCS);

for (const [name, rel] of REQUIRED) {
  const abs = path.join(ROOT, rel);
  const exists = fs.existsSync(abs);

  // A stub file satisfies "exists" but not the intent. 500 bytes is well below
  // any of these documents and well above a placeholder.
  const size = exists ? fs.statSync(abs).size : 0;
  check(`T-DOC-${name}`, exists && size > 500, exists ? `${rel} (${size} B)` : `${rel} MISSING`);
}

// The traceability document must be a faithful rendering of the catalogue.
const regen = spawnSync(process.execPath, ['tools/generate-traceability.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 60_000,
});
check('T-DOC-traceability-current', regen.status === 0,
  regen.status === 0
    ? 'document matches the catalogue'
    : (regen.stderr || regen.stdout || '').trim().split('\n')[0]);

// The page inventory is generated from the review catalogue. Two hand-written
// inventories once disagreed (4 preview vs 19) and both looked authoritative;
// deriving the document removed the possibility.
const inventory = spawnSync(process.execPath, ['tools/generate-page-inventory.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 300_000,
});
check('T-DOC-page-inventory-current', inventory.status === 0,
  inventory.status === 0
    ? 'document matches the catalogue'
    : (inventory.stderr || inventory.stdout || '').trim().split('\n')[0]);

/*
 * The Phase 2 and Phase 4 deliverables are generated too, and for the same
 * reason as everything else here: the decision register restates owner
 * decisions that live in another file, and the page inventory restates what a
 * browser observed. Either one becomes a lie the moment its source changes and
 * the document does not, and neither would fail anything.
 */
const decisionRegister = spawnSync(process.execPath, ['tools/generate-decision-register.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
check('T-DOC-phase2-register-current', decisionRegister.status === 0,
  decisionRegister.status === 0
    ? 'PHASE2_DECISION_REGISTER.md matches the register of record'
    : (decisionRegister.stderr || decisionRegister.stdout || '').trim().split('\n')[0]);

/*
 * The page inventory is expensive to regenerate (it drives a browser across
 * every route) and its source JSON is dated, so only the markdown-vs-json
 * comparison runs here. A scan that predates a route change is caught by
 * tests-ci/visual instead, where a browser is already running.
 */
const pageInventory = spawnSync(process.execPath, ['tools/generate-page-inventory-md.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
check('T-DOC-page-inventory-browser-current', pageInventory.status === 0,
  pageInventory.status === 0
    ? 'PAGE_INVENTORY.md matches the browser scan'
    : (pageInventory.stderr || pageInventory.stdout || '').trim().split('\n')[0]);

/*
 * The Phase 1 compliance matrix is generated from the employer's own document
 * joined to owner-written records. Checking it here means a record edited
 * without regenerating, or a source document that moved, fails the build
 * instead of leaving a report that disagrees with its evidence.
 */
const phase1 = spawnSync(process.execPath, ['tools/generate-phase1-matrix.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
check('T-DOC-phase1-matrix-current', phase1.status === 0,
  phase1.status === 0
    ? 'PHASE1_REQUIREMENT_COMPLIANCE.md matches the source document and the records'
    : (phase1.stderr || phase1.stdout || '').trim().split('\n')[0]);

/*
 * The acceptance document is not generated, but every number in it is. Checking
 * those numbers against their sources is what keeps a hand-written summary from
 * drifting away from the things it summarises.
 */
{
  const r = spawnSync(process.execPath, ['tools/checks/final-report-claims.mjs'], { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });
  const count = (r.stdout ?? '').match(/(\d+)\/(\d+) ---/);
  check('T-DOC-acceptance-claims', r.status === 0,
    r.status === 0 ? `every number in the acceptance document matches its source (${count ? count[1] + '/' + count[2] : 'ok'})` : (r.stderr || r.stdout || '').trim().split('\n').slice(-2).join(' '));
}

/*
 * The visual record and the deployment readiness report are generated artefacts
 * too. Both carry a --check that refuses a stale file, so they belong here beside
 * the other T-DOC guards rather than in someone's checklist.
 */
for (const [id, script, label] of [
  ['T-DOC-visual-record', 'tools/reconciliation/visual-report.mjs', 'the page-by-page record matches its review files'],
  ['T-DOC-deployment-readiness', 'tools/reconciliation/deployment-readiness.mjs', 'the gate report matches tools/gates.json and the measured host'],
]) {
  const r = spawnSync(process.execPath, [script, '--check'], { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });
  check(id, r.status === 0, r.status === 0 ? label : (r.stderr || r.stdout || '').trim().split('\n').slice(-2).join(' '));
}

/*
 * The three-column status split must cover every requirement row. A split that
 * silently covers 119 of 121 is worse than no split, because it reports a
 * smaller denominator and nobody notices which two rows vanished.
 */
const split = spawnSync(process.execPath, ['tools/reconciliation/status-split.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
const splitTotal = Number((split.stdout ?? '').match(/rows:\s*(\d+)/)?.[1] ?? 0);
check('T-DOC-requirement-status-split', split.status === 0 && splitTotal === 121,
  split.status === 0
    ? `implementation, test and evidence are recorded separately for all ${splitTotal} rows`
    : (split.stderr || split.stdout || '').trim().split('\n').slice(-2).join(' '));

/*
 * The reconciliation is the guard that no requirement in the employer's document
 * left the matrix silently.
 *
 * It fails the suite in two ways and both matter: when the generated files are
 * stale, and when any row of the 137-row decomposition has no recorded reason for
 * being absent from the 121-row one. The second is the check that would have
 * caught this whole class of drift a month ago — a matrix that quietly loses six
 * rows of one section still passes every other test in this repository.
 */
const reconcile = spawnSync(process.execPath, ['tools/reconciliation/matrix-reconcile.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
check('T-DOC-requirement-reconciliation', reconcile.status === 0,
  reconcile.status === 0
    ? 'every row of the 137-row decomposition is accounted for against the 121-row one'
    : (reconcile.stderr || reconcile.stdout || '').trim().split('\n').slice(-2).join(' '));

/*
 * The visual acceptance document is generated from measurements plus the
 * per-page review files, and it must not drift from them: an acceptance report
 * that disagrees with its own evidence is worse than no report, because it is
 * read as proof.
 */
const visualAcceptance = spawnSync(process.execPath, ['tools/checks/visual-audit-render.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
check('T-DOC-visual-acceptance-current', visualAcceptance.status === 0,
  visualAcceptance.status === 0
    ? 'VIRA_CRM_FINAL_VISUAL_ACCEPTANCE.md matches its measurements and reviews'
    : (visualAcceptance.stderr || visualAcceptance.stdout || '').trim().split('\n')[0]);

/*
 * The schema and RBAC documents are generated from the live database, for the
 * same reason as the page inventory: a hand-maintained access-control matrix is
 * wrong the first time someone adds a permission, and it still looks
 * authoritative. Checking them here means drift fails the build.
 */
const schemaDoc = spawnSync(process.execPath, ['tools/generate-schema-doc.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 300_000,
});
check('T-DOC-database-schema-current', schemaDoc.status === 0,
  schemaDoc.status === 0
    ? 'DATABASE_SCHEMA.md matches the database'
    : (schemaDoc.stderr || schemaDoc.stdout || '').trim().split('\n')[0]);

const rbacDoc = spawnSync(process.execPath, ['tools/generate-rbac-doc.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 300_000,
});
check('T-DOC-rbac-matrix-current', rbacDoc.status === 0,
  rbacDoc.status === 0
    ? 'RBAC_PERMISSION_MATRIX.md matches the seeded roles'
    : (rbacDoc.stderr || rbacDoc.stdout || '').trim().split('\n')[0]);

/*
 * The release manifest counts and checksums the tree. Like the others it is
 * generated, because a manifest that lists "298 PHP files" and is checked by
 * nobody is the document most likely to be believed.
 */
const manifest = spawnSync(process.execPath, ['tools/generate-release-manifest.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});
check('T-DOC-release-manifest-current', manifest.status === 0,
  manifest.status === 0
    ? 'RELEASE_MANIFEST.md matches the working tree'
    : (manifest.stderr || manifest.stdout || '').trim().split('\n')[0]);

/*
 * The four acceptance reports are generated, and a generated report nobody
 * regenerates is worse than a hand-written one: it carries a timestamp, a clean
 * table, and numbers from three commits ago.
 *
 * Each generator is re-run in memory and compared, rather than checking a hash:
 * a hash would also pass if the generator itself were wrong the same way twice.
 */
const STATUS_REPORTS = [
  ['acceptance-status.mjs', 'docs/audits/VIRA_CRM_ACCEPTANCE_STATUS.md'],
  ['product-status-reports.mjs', 'docs/audits/PRODUCT_IMPLEMENTATION_STATUS.md'],
  ['matrix-reconcile.mjs', 'docs/audits/REQUIREMENT_RECONCILIATION.md'],
  ['test-coverage-matrix.mjs', 'docs/audits/REQUIREMENT_TEST_COVERAGE.md'],
  /*
   * The acceptance package embeds the HEAD sha and the dirty-file count, so it is
   * stale the moment anything changes — which is correct and is why it is checked
   * rather than trusted. A package claiming a clean tree while the tree is dirty is
   * the worst possible first table.
   */
  // The package is the one report that describes its own commit, so its status block
  // is normalized away before comparison (see the generator for why).
  ['acceptance-package.mjs', 'docs/audits/ACCEPTANCE_PACKAGE.md', /<!-- volatile:begin -->[\s\S]*?<!-- volatile:end -->/, ['--check']],
];

for (const [tool, doc, volatile, args = []] of STATUS_REPORTS) {
  const rel = 'tools/reconciliation/' + tool;
  const before = fs.readFileSync(path.join(ROOT, doc), 'utf8');

  const run = spawnSync(process.execPath, [rel, ...args], {
    cwd: ROOT, encoding: 'utf8', timeout: 300_000,
  });

  const after = fs.readFileSync(path.join(ROOT, doc), 'utf8');
  const name = doc.split('/').pop().replace('.md', '');

  // A volatile block is a claim about the tree the file came from; it is normalized
  // rather than compared, so the rest of the document still has to be current. The
  // block must still exist, or the normalization would silently disable the check.
  const hasVolatile = !volatile || volatile.test(before);
  const stable = (text) => (volatile ? text.replace(volatile, '<!-- volatile -->') : text);

  check(
    'T-DOC-' + name + '-current',
    run.status === 0 && hasVolatile && stable(before) === stable(after),
    run.status !== 0
      ? (run.stderr || run.stdout || '').trim().split('\n')[0]
      : (!hasVolatile
        ? doc + ' lost its volatile block, so it can no longer be checked'
        : (stable(before) === stable(after)
          ? doc + ' is current' + (volatile ? ' (self-describing block normalized)' : '')
          : doc + ' is stale — regenerate with node ' + rel)),
  );
}

// F0 file-workspace traceability is generated from the requirements document;
// like the main matrix it must not be hand-edited or left stale.
const fileTrace = spawnSync(process.execPath, ['docs/tools/generate-file-traceability.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 60_000,
});
// F0 lesson: a document promised docs/database/file-erd.dot and a renderer
// invocation that never existed. A dangling path reference is a documentation
// defect that reads as fact, so every concrete repo path named in the FILE docs
// must resolve. Only paths under directories that exist and hold real files are
// scanned, which keeps this free of false positives.
const FILE_DOC_FILES = FILE_DOCS.map(([, rel]) => rel);
const PATH_RE = /`((?:docs|tools)\/(?:diagrams|database|tools|adr)?[^`\s]*?\.(?:dot|svg|png|mjs|md))`/g;
const dangling = [];
for (const rel of FILE_DOC_FILES) {
  const abs = path.join(ROOT, rel);
  if (!fs.existsSync(abs)) continue;
  const text = fs.readFileSync(abs, 'utf8');
  for (const m of text.matchAll(PATH_RE)) {
    const ref = m[1];
    if (ref.includes('*') || ref.includes('…')) continue;
    if (!fs.existsSync(path.join(ROOT, ref))) dangling.push(`${path.basename(rel)} → ${ref}`);
  }
}
check('T-DOC-referenced-paths', dangling.length === 0,
  dangling.length === 0
    ? 'every concrete path named in the FILE docs exists'
    : `${dangling.length} dangling: ${dangling.slice(0, 3).join(' · ')}`);

// The decision matrix is generated from one classification table. A hand edit
// would let the 13-vs-16 class of drift return, so staleness is a hard failure.
const matrix = spawnSync(process.execPath, ['docs/tools/generate-decision-matrix.mjs', '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 60_000,
});
check('T-DOC-decision-matrix-current', matrix.status === 0,
  matrix.status === 0
    ? 'decision matrix matches its classification source'
    : (matrix.stderr || matrix.stdout || '').trim().split('\n')[0]);

check('T-DOC-file-traceability-current', fileTrace.status === 0,
  fileTrace.status === 0
    ? 'file requirements traceability matches its source'
    : (fileTrace.stderr || fileTrace.stdout || '').trim().split('\n')[0]);

// The status map must cover the catalogue exactly — an unmapped requirement is
// invisible, and an unknown id means the catalogue renamed something.
const statusMap = JSON.parse(
  fs.readFileSync(path.join(ROOT, 'tools/traceability-status.json'), 'utf8')
);
const ids = Object.keys(statusMap);
/* OUT_OF_SCOPE was added when the traceability review found twelve REQ-16
 * records and the Installer (REQ-15.03) recorded as NOT_IMPLEMENTED. They are
 * not broken commitments — they were never commitments. The vocabulary has to
 * contain the distinction, otherwise the only way to say "not in scope" is to
 * say "not done", and the dashboard reads as unfinished work. */
const validStatuses = ['VERIFIED', 'PARTIAL', 'NOT_VERIFIED', 'NOT_IMPLEMENTED', 'BLOCKED', 'OUT_OF_SCOPE'];
const badStatus = ids.filter((id) => !validStatuses.includes(statusMap[id][0]));

check('T-DOC-status-vocabulary', badStatus.length === 0,
  badStatus.length === 0
    ? `${ids.length} requirements use the permitted statuses`
    : `invalid status on: ${badStatus.join(', ')}`);

check('T-DOC-status-evidence', ids.every((id) => typeof statusMap[id][1] === 'string'
  && statusMap[id][1].trim().length > 0),
  'every requirement carries an evidence field');

// Gate A documents must still be intact — the directive says they are the
// baseline and are not to be rewritten.
const GATE_A = ['docs/phase-3/00-GATE-A-REPORT.md', 'docs/phase-3/README.md',
  'docs/phase-3/16-open-decisions.md'];
check('T-DOC-gate-a-intact', GATE_A.every((p) => fs.existsSync(path.join(ROOT, p))),
  `${GATE_A.length} Gate A documents present`);

/*
 * EVERY ARTEFACT NAMED IN THE REMEDIATION PLAN MUST EXIST.
 *
 * The plan's traceability table claims, per requirement, which test PROVES it.
 * Four of those names were scripts that had never existed — `contract-file-flow`,
 * `seo-reminder-workflow`, `employee-contract-file`, `reminder-lifecycle` — and a
 * fifth named `pdf-protection` as a `.mjs` when the proof is a Python file. A row
 * that says "verified, see X" where X does not exist is worse than an empty row:
 * it ends the search. Nobody looks for a missing test when one is named.
 *
 * So parse the names out of that table and require each to resolve to a file.
 * The table is prose in Persian, but the artefact names are Latin identifiers in
 * backticks — which makes them machine-checkable without changing the document.
 */
const PLAN = path.join(ROOT, 'docs/IMPLEMENTATION_REMEDIATION_PLAN.md');
const SEARCH = [
  'tools/checks', 'tests/Feature', 'tests/Unit', 'docs', 'app',
];

if (fs.existsSync(PLAN)) {
  const plan = fs.readFileSync(PLAN, 'utf8');

  /*
   * Only rows of the traceability table: a line that begins with `| N |` and has
   * at least eight pipes. Scanning the whole document would pick up illustrative
   * names in the prose — including the correction note that lists the four
   * broken ones on purpose.
   */
  const rows = plan.split('\n').filter((l) => /^\|\s*\d+\s*\|/.test(l));

  const named = new Set();
  for (const row of rows) {
    for (const m of row.matchAll(/`([A-Za-z][\w./-]*(?:\.(?:mjs|php|py|md))?)`/g)) {
      const token = m[1];
      // Requirement ids and decision ids are not artefacts.
      if (/^(CR|GAP|REQ|WP)-/.test(token)) continue;
      // Bare words like `customer` in prose are not filenames either.
      if (!/[.\/]/.test(token) && !/^(?![a-z])/.test(token)) continue;
      named.add(token);
    }
  }

  const resolves = (token) => {
    if (token.includes('/')) {
      if (fs.existsSync(path.join(ROOT, token))) return true;

      return SEARCH.some((dir) => fs.existsSync(path.join(ROOT, dir, token)));
    }
    for (const dir of SEARCH) {
      for (const ext of ['', '.mjs', '.php', '.py', '.md']) {
        if (fs.existsSync(path.join(ROOT, dir, token + ext))) return true;
      }
    }
    return false;
  };

  const dangling = [...named].filter((t) => !resolves(t));

  check('T-DOC-artefacts-exist', dangling.length === 0,
    dangling.length === 0
      ? `every artefact named in the plan's traceability table resolves (${named.size} names)`
      : `${dangling.length} named but absent: ${dangling.join(', ')}`);
} else {
  check('T-DOC-artefacts-exist', false, `${path.relative(ROOT, PLAN)} is missing`);
}


/* ── installer lock path ────────────────────────────────────────────────────
 * The lock file is `storage/installer.lock` (Installer::LOCK). Documentation
 * and checklists drifted three times to `install.lock`, which names a file
 * that does not exist — a checklist item that can never be ticked, and worse,
 * an operator looking for the wrong file will conclude the installer is
 * already locked when it is not.
 *
 * The truth is read from the source constant, not hard-coded here, so a rename
 * in code updates this check instead of silently invalidating it.
 */
{
  const src = fs.readFileSync(path.join(ROOT, 'app/Services/Install/Installer.php'), 'utf8');
  const m = src.match(/public const LOCK = '([^']+)'/);
  const realName = m ? m[1] : null;

  if (realName === null) {
    check('T-DOC-installer-lock-path', false, "could not read Installer::LOCK from source");
  } else {
    /* `install.locked` is a Blade VIEW name and is legitimate; so is the
     * discussion of the rename in the two acceptance documents that explain it.
     * Everything else that writes `install.lock` without the `er` is a
     * reference to a file that does not exist. */
    const offenders = [];
    const walk = (dir) => {
      for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) {
          if (['node_modules', 'vendor', '.git', 'storage', 'dist'].includes(e.name)) continue;
          walk(p);
        } else if (/\.(md|php|sh|mjs|js|txt|yml|yaml)$/.test(e.name)) {
          let body = fs.readFileSync(p, 'utf8');
          body.split('\n').forEach((line, i) => {
            if (/install\.locked/.test(line)) return;
            /* `installer-lock-note` is the explicit opt-out for a line that is
             * DISCUSSING the wrong path: the two acceptance documents that
             * record the correction, and this check's own comment. Without an
             * opt-out the check would forbid documenting its own existence. */
            if (/installer-lock-note/.test(line)) return;
            if (/(^|[^er])install\.lock(?!ed)/.test(line)) {
              offenders.push(`${path.relative(ROOT, p)}:${i + 1}`);
            }
          });
        }
      }
    };
    walk(path.join(ROOT, 'docs'));
    walk(path.join(ROOT, 'app'));
    /* tools/ is walked except this file: its own comments have to name the
     * wrong path in order to explain what it is guarding against, and a check
     * that cannot describe its own subject is useless. */
    for (const e of fs.readdirSync(path.join(ROOT, 'tools/checks'))) {
      if (e === 'docs-integrity.mjs') continue;
      if (/\\.(md|php|sh|mjs|js|txt|yml|yaml)$/.test(e)) {
        let body = fs.readFileSync(path.join(ROOT, 'tools/checks', e), 'utf8');
        body.split('\n').forEach((line, i) => {
          if (/install\\.locked/.test(line)) return;
          if (/installer-lock-note/.test(line)) return;
          if (/(^|[^er])install\\.lock(?!ed)/.test(line)) {
            offenders.push(`tools/checks/${e}:${i + 1}`);
          }
        });
      }
    }

    check('T-DOC-installer-lock-path', offenders.length === 0,
      offenders.length === 0
        ? `every reference names ${realName}, the value in Installer::LOCK`
        : `${offenders.length} reference(s) to a non-existent lock path: ${offenders.slice(0, 5).join(', ')}`);
  }
}

const passed = results.filter((r) => r.ok).length;
console.log(`\n--- summary ---\n${passed}/${results.length} passed`);
process.exit(passed === results.length ? 0 : 1);
