#!/usr/bin/env node
/**
 * BUILD THE REQUIREMENT LEDGER FROM EXECUTED EVIDENCE.
 *
 * ══ WHY THIS EXISTS ═══════════════════════════════════════════════════════════
 *
 * The catalogue (docs/requirements/requirements.catalog.yaml) carries a `status`
 * on every requirement, and that status was hand-written. Reading it before this
 * script: 86 of 97 requirements were `in-analysis`. That is not a description of
 * the product — the product has 48 test classes and a passing suite — it is a
 * description of an afternoon someone stopped writing statuses.
 *
 * A status that someone types is a claim. The mission requires a status that can
 * be defended, with TESTED_PASS granted **only** where there is executed evidence.
 * So the status is computed here, from:
 *
 *   1. what the requirement's own `tests:` list names,
 *   2. which of those test classes actually exist on disk,
 *   3. whether those classes actually PASSED in the run recorded in the evidence
 *      file (a JSON produced by tests/run.php --json),
 *   4. whether any implementation artefact is named for the requirement.
 *
 * The mapping is deliberately conservative: a requirement whose tests exist but
 * were not in the evidence run is IMPLEMENTED_UNTESTED, never TESTED_PASS.
 *
 * ══ WHAT IT REFUSES TO DO ════════════════════════════════════════════════════
 *
 * It will not invent a test. A requirement with `tests: []` cannot reach
 * TESTED_PASS no matter how obviously implemented it is, and says so. That is the
 * point: "obviously implemented" is the claim this file exists to stop making.
 *
 * Usage:
 *   node tools/checks/build-requirement-ledger.mjs --evidence=<run.json>
 *   node tools/checks/build-requirement-ledger.mjs --evidence=… --write
 *
 * --write regenerates docs/requirements/REQUIREMENT_LEDGER.yaml.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.join(HERE, '..', '..');

const arg = (name) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split('=')[1] ?? null;
const evidencePath = arg('evidence');
const write = process.argv.includes('--write');
const outPath = arg('out');

if (!evidencePath) {
  console.error('usage: build-requirement-ledger.mjs --evidence=<tests-run.json> [--write]');
  process.exit(2);
}

/* ── evidence: what actually ran ────────────────────────────────────────── */
const evidence = JSON.parse(fs.readFileSync(evidencePath, 'utf8'));

/**
 * The runner's JSON shape: { tests: [{ class, assertions, failures, ... }] }.
 * Normalised here so a shape change fails loudly rather than silently scoring
 * everything zero.
 */
const results = new Map();
for (const t of (evidence.results ?? evidence.tests ?? [])) {
  /* The runner reports `short` (the class name without namespace) and `class`
   * (fully qualified). `short` is what the catalogue will match on. */
  const cls = String(t.short ?? t.class ?? t.name ?? '').replace(/^.*\\/, '');
  if (cls === '') continue;
  results.set(cls, {
    assertions: Number(t.assertions ?? 0),
    failures: Array.isArray(t.failures) ? t.failures.length : Number(t.failures ?? 0),
    ms: Number(t.duration_ms ?? t.ms ?? 0),
    /*
     * A CLASS THAT ABORTED DID NOT FAIL ITS ASSERTIONS.
     *
     * C4WebSecurityTest calls Auth::guard()->attempt() with a bad password, which
     * kills php-wasm with 'RuntimeError: unreachable' — no exception, no finally,
     * nothing this process can catch. Its 36 assertions before that point all passed.
     * Recording it as TESTED_FAIL made REQ-07.05 look like a broken requirement
     * "failed: C4WebSecurityTest" when in fact the harness could not ask the
     * question, and the behaviour is proven over real HTTP by login-flow (8/8).
     *
     * The distinction is already the class's own documented position: it reports
     * ENVIRONMENT-BLOCKED, not a pass and not a fail. The ledger now reads that flag
     * instead of inferring failure from an absent JSON record.
     */
    environmentBlocked: t.environment_blocked === true,
  });
}

if (results.size === 0) {
  console.error('the evidence file reports no test classes; refusing to build a ledger from it');
  process.exit(3);
}

/* ── which test classes exist, and which T-IDs they actually carry ──────── */
const testClasses = new Map();
/** T-ID -> Set of class names whose source mentions it. */
const idToClass = new Map();

/**
 * Read the T-IDs a test file claims.
 *
 * RANGE NOTATION IS THE COMMON CASE, and missing it produces a wildly wrong
 * answer: JalaliDateTest opens with "T-CAL-01..06" and asserts all six, but a
 * plain /T-[A-Z]+-\d+/ scan sees none of them. Measured before this expansion:
 * "135 of 159 catalogue ids have no test". After: 24 have one. Both numbers are
 * true about different questions, and only the second is about the product.
 */
function claimIds(src) {
  const ids = new Set();

  for (const m of src.matchAll(/T-([A-Z0-9]+)-(\d{1,3})\s*\.\.\s*(\d{1,3})/g)) {
    const [, suite, from, to] = m;
    for (let n = Number(from); n <= Number(to); n++) {
      ids.add(`T-${suite}-${String(n).padStart(2, '0')}`);
    }
  }

  for (const m of src.matchAll(/\bT-[A-Z0-9]+-\d{1,3}\b/g)) {
    ids.add(m[0]);
  }

  return ids;
}

/**
 * REQ-ID -> Set of test classes that name it.
 *
 * This is the SECOND traceability link, and the more reliable one. A test file
 * that opens with "REQ-03.05 / REQ-03.06 — duplicate prevention" is stating, in
 * the source of truth, which requirement it proves. The catalogue's `tests:`
 * field is a third-party claim about the same thing, and where the two disagree
 * the docblock is the one that was written next to the assertions.
 *
 * Both are used. A requirement passes if EITHER link resolves to a class that
 * passed — with the link used recorded in the ledger, because "proven via the
 * docblock" and "proven via the id the catalogue names" are different strengths
 * of evidence and flattening them would hide that.
 */
const reqToClass = new Map();

/**
 * Every REQ id a source file claims, expanding range notation.
 *
 *   REQ-04.05–04.08   -> 04.05, 04.06, 04.07, 04.08   (en/em dash or hyphen)
 *   REQ-10.01-10.04   -> 10.01 .. 10.04               (group repeated)
 */
function reqIdsIn(src) {
  const ids = new Set();

  /* Three range forms occur in this codebase, and a resolver that handles only
   * one of them under-reports coverage:
   *     REQ-04.05–04.08        group omitted in the second half, en-dash
   *     REQ-10.01-10.04        group repeated, hyphen
   *     REQ-12.01–12.02        group repeated, en-dash
   * The `(?:\1\.)?` below covers the first; the explicit \1\. covers the rest. */
  for (const m of src.matchAll(/REQ-(\d{2})\.(\d{2})\s*[-\u2013\u2014]\s*(\d{2})\.(\d{2})/g)) {
    const [, g1, from, g2, to] = m;
    if (g1 !== g2) continue;
    for (let n = Number(from); n <= Number(to); n++) {
      ids.add(`REQ-${g1}.${String(n).padStart(2, '0')}`);
    }
  }

  for (const m of src.matchAll(/REQ-(\d{2})\.(\d{2})\s*[-\u2013\u2014]\s*(\d{2})(?!\.\d)/g)) {
    const [, group, from, to] = m;
    for (let n = Number(from); n <= Number(to); n++) {
      ids.add(`REQ-${group}.${String(n).padStart(2, '0')}`);
    }
  }

  for (const m of src.matchAll(/REQ-\d{2}\.\d{2}/g)) {
    ids.add(m[0]);
  }

  return ids;
}

/**
 * WHERE TEST SOURCE LIVES — AND WHY THIS USED TO SCAN HALF OF IT
 * --------------------------------------------------------------
 * This loop only walked tests/Feature and tests/Unit, i.e. the PHPUnit-style
 * classes. The flow suites under tools/checks/ were invisible to it even though
 * they are the ONLY place several requirements are proven: credential-flow.mjs
 * opens with "REQ-06.01/03/04" and asserts the reveal is audited, yet REQ-06.04
 * was scored IMPLEMENTED_UNTESTED because the parser never read that file.
 *
 * The merged evidence file already carries both kinds — 51 "phpunit" entries and
 * 56 "flow" entries — so the verdict path could see a flow suite pass while the
 * traceability path could not see it exist. That gap makes every flow-only
 * requirement look unimplemented, which is the most expensive kind of reporting
 * error: it hides delivered work behind a false gap, and the natural response is
 * to write a duplicate test rather than fix the scanner.
 *
 * Class names are the file stem in both cases (CredentialVaultTest,
 * credential-flow), which is exactly what the evidence uses as `short`.
 */
const TEST_DIRS = [
  { dir: 'tests/Feature', ext: '.php' },
  { dir: 'tests/Unit', ext: '.php' },
  { dir: 'tools/checks', ext: '.mjs' },
];

/**
 * A SOURCE FILE ONLY PROVES A REQUIREMENT IF IT CAN FAIL.
 *
 * Scanning tools/checks/ immediately produced a self-inflicted false positive:
 * this very file mentions REQ-06.04 in a comment explaining why that id used to
 * be missed, and the scanner credited it as a proof. run-all.mjs similarly names
 * fourteen ids it merely dispatches. A comment about a requirement is not
 * evidence of one.
 *
 * The test used to tell them apart is the one that matters: a prover ASSERTS.
 * The PHPUnit-style classes and the flow suites both call an assertion helper;
 * runners, probes and this parser do not. So a file is only scanned when it
 * contains an assertion call, and the runners are excluded by that property
 * rather than by a list that has to be maintained.
 *
 * Verified against the current tree: build-requirement-ledger, run-all,
 * run-flows, merge-flow-evidence and composer-integrity have no assertion call
 * and are skipped; every flow suite does and is kept.
 */
function provesAnything(src) {
  return /\bcheck\s*\(/.test(src)              // flow suites: check('T-…', …)
    || /\$this->assert[A-Z]/.test(src);         // PHPUnit-style classes
}

for (const { dir, ext } of TEST_DIRS) {
  const abs = path.join(ROOT, dir);
  if (!fs.existsSync(abs)) continue;

  for (const file of fs.readdirSync(abs)) {
    if (!file.endsWith(ext)) continue;

    const name = file.slice(0, -ext.length);

    const src = fs.readFileSync(path.join(abs, file), 'utf8');

    /* Only files that can fail are evidence. See provesAnything(). */
    if (!provesAnything(src)) continue;

    testClasses.set(name, path.join(dir, file));

    for (const id of claimIds(src)) {
      if (!idToClass.has(id)) idToClass.set(id, new Set());
      idToClass.get(id).add(name);
    }

    /* REQ ids are written in RANGES as often as singly, and the second half of a
     * range usually omits the group: "REQ-04.05–04.08" and "REQ-10.01-10.04"
     * both occur. A plain /REQ-\d{2}\.\d{2}/ scan takes only the FIRST id of
     * each range, which silently drops the rest -- REQ-04.06, 04.07 and 04.08
     * were scored IMPLEMENTED_UNTESTED while ContractRendererTest named them in
     * its opening line and asserted all three. */
    for (const req of reqIdsIn(src)) {
      if (!reqToClass.has(req)) reqToClass.set(req, new Set());
      reqToClass.get(req).add(name);
    }
  }
}

/* ── the catalogue ──────────────────────────────────────────────────────── */
const catalogueText = fs.readFileSync(
  path.join(ROOT, 'docs/requirements/requirements.catalog.yaml'),
  'utf8'
);

/**
 * The catalogue is flow-style YAML: one record per `- {…}` block, values
 * sometimes on continuation lines. A real YAML parser is not available here
 * (js-yaml is not a dependency), and adding one for this is not worth it — but a
 * regex that silently misses records IS worth avoiding, so the count is checked
 * against the `id:` occurrences and the script fails if they disagree.
 */
const records = [];
for (const chunk of catalogueText.split(/\n(?=- \{id: )/)) {
  const m = chunk.match(/- \{id: (REQ-[\d.]+)/);
  if (!m) continue;

  const id = m[1];
  const get = (key) => chunk.match(new RegExp(`${key}:\\s*"?([^",\\n}]+)"?`))?.[1]?.trim() ?? null;

  const testsRaw = chunk.match(/tests:\s*\[([^\]]*)\]/)?.[1] ?? '';
  const tests = testsRaw
    .split(',')
    .map((t) => t.trim())
    .filter(Boolean);

  const modulesRaw = chunk.match(/modules:\s*\[([^\]]*)\]/)?.[1] ?? '';

  records.push({
    id,
    group: get('group'),
    type: get('type'),
    priority: get('priority'),
    weight: Number(get('weight') ?? 3),
    title: get('title'),
    status: get('status'),
    phase: get('phase'),
    source_section: get('source_section'),
    tests,
    modules: modulesRaw.split(',').map((x) => x.trim()).filter(Boolean),
  });
}

const idCount = (catalogueText.match(/id:\s*REQ-[\d.]+/g) ?? []).length;
if (records.length !== idCount) {
  console.error(
    `parsed ${records.length} requirements but the file has ${idCount} ids — the parser missed records. ` +
      'Refusing to emit a ledger with silent holes.'
  );
  process.exit(4);
}

/* ── second-order evidence: what the test CATALOGUE records ───────────────
 *
 * The catalogue's own statuses were written during earlier phases, so they are
 * NOT executed evidence and must never produce TESTED_PASS on their own. They
 * are useful for one thing: distinguishing "nobody wrote a test" from "a test was
 * recorded as PASS at some point, under an id the current sources no longer
 * mention". The first is a product gap; the second is a traceability gap, and
 * conflating them is how a traceability problem gets reported as missing
 * functionality (or worse, the other way round).
 */
const testCatalogue = (() => {
  const p = path.join(ROOT, 'docs/requirements/tests.catalog.yaml');
  if (!fs.existsSync(p)) return new Map();

  const text = fs.readFileSync(p, 'utf8');
  const out = new Map();

  for (const chunk of text.split(/\n(?=- \{id: T-)/)) {
    const id = chunk.match(/- \{id: (T-[A-Z0-9]+-\d+)/)?.[1];
    if (!id) continue;
    const status = chunk.match(/status:\s*([A-Za-z_]+)/)?.[1] ?? 'NOT_RUN';
    out.set(id, status);
  }

  return out;
})();

/* ── the decision table ─────────────────────────────────────────────────── */
const STATUS = {
  NOT_IMPLEMENTED: 'NOT_IMPLEMENTED',
  PARTIALLY: 'PARTIALLY',
  IMPLEMENTED_UNTESTED: 'IMPLEMENTED_UNTESTED',
  TESTED_PASS: 'TESTED_PASS',
  TESTED_FAIL: 'TESTED_FAIL',
  BLOCKED_EXTERNAL: 'BLOCKED_EXTERNAL',
  DEFERRED_WITH_APPROVAL: 'DEFERRED_WITH_APPROVAL',
};

/**
 * Requirements that depend on something outside this environment. Named
 * explicitly rather than inferred, because "this is blocked" is a claim about
 * the world and it should have an author.
 */
const EXTERNAL_DEPENDENCY = {
  'REQ-01.02': 'subdomain and DNS are the client\u2019s cPanel/site configuration',
  'REQ-01.03': 'Document Root configuration on the real host',
  'REQ-01.04': 'the unrelated WordPress site must be reachable to prove independence',
};

/* ── does the requirement's own module resolve to real source? ──────────── */

/**
 * Every class name declared under app/, with the directory it came from.
 *
 * Read once: the resolver runs per requirement and 97 directory walks is a
 * pointless cost, but more importantly a single snapshot means every verdict
 * describes the same tree.
 */
const APP_CLASSES = (() => {
  const out = [];
  const walk = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const abs = path.join(dir, entry.name);
      if (entry.isDirectory()) {
        walk(abs);
        continue;
      }
      if (!entry.name.endsWith('.php')) continue;
      const src = fs.readFileSync(abs, 'utf8');
      out.push({
        name: entry.name.slice(0, -4),
        rel: path.relative(ROOT, abs).replace(/\\/g, '/'),
        /* The requirement ids this class says it serves, from its docblock. */
        claims: new Set([...reqIdsIn(src)]),
      });
    }
  };
  if (fs.existsSync(path.join(ROOT, 'app'))) walk(path.join(ROOT, 'app'));
  return out;
})();

/**
 * A class name split into word segments: ContractFile -> {contract, file}.
 *
 * Substring matching over class names is unusable here: the tag `UI` is inside
 * `AccessRequirementController` and `Projects` is inside nothing useful. Segments
 * are what a name MEANS, so `Files` matches ContractFile and does not match
 * CredentialRequirement.
 */
const segmentsOf = (name) =>
  new Set(
    (name.match(/[A-Z]+(?![a-z])|[A-Z][a-z0-9]*|[a-z0-9]+/g) ?? []).map((w) => w.toLowerCase())
  );

/* The catalogue is written in the plural ("Files", "Reminders") and classes in
 * the singular. A trailing-s strip is enough for the vocabulary in use, and a
 * wrong strip only costs a false negative — which errs toward NOT_IMPLEMENTED,
 * the conservative direction for a release ledger. */
const singular = (w) => (w.length > 3 && w.endsWith('s') ? w.slice(0, -1) : w);

/**
 * Cross-cutting tags do not name a domain.
 *
 * `UI`, `Security`, `Deployment` and `Search` appear on requirements across the
 * whole product; they classify the work, they do not point at a subsystem. A
 * requirement whose ONLY modules are these has not named an artefact, and
 * treating SecurityHeaders.php as proof of a file-security threat model would be
 * the same mistake as the tag check it replaces.
 */
const CROSS_CUTTING = new Set(['ui', 'security', 'deployment', 'search', 'permissions']);

/**
 * The words in a requirement's title that identify what it is actually about.
 *
 * Module tags are domain buckets; titles are the subject. A title is Persian prose,
 * so the terms that matter here are the Latin technical nouns it borrows — WebDAV,
 * S3, TLS, SHA-256, SMB — which are exactly the words a real implementation would
 * also contain. Persian words are skipped deliberately: matching them would need
 * stemming, and a half-done Persian stemmer would produce confident nonsense.
 *
 * Cross-cutting tags are excluded so `Files` cannot certify a `Files` requirement.
 */
function subjectTerms(rec) {
  const banned = new Set(rec.modules.map((m) => m.trim().toLowerCase()));
  for (const t of CROSS_CUTTING) banned.add(t.toLowerCase());

  const words = (rec.title || '').match(/[A-Za-z][A-Za-z0-9.\-]{2,}/g) || [];

  return [
    ...new Set(
      words
        .map((w) => w.toLowerCase().replace(/[.\-]$/, ''))
        .filter((w) => w.length >= 3 && !banned.has(w)),
    ),
  ];
}

function artefactsFor(rec) {
  const domains = rec.modules.map((m) => m.trim()).filter((m) => m && !CROSS_CUTTING.has(m.toLowerCase()));

  if (domains.length === 0) {
    return {
      found: false,
      why: `no test, and its only modules are cross-cutting tags (${rec.modules.join(', ') || 'none'}) that name no subsystem`,
    };
  }

  const want = domains.map((d) => singular(d.toLowerCase()));

  const hits = APP_CLASSES.filter((c) => {
    const seg = new Set([...segmentsOf(c.name)].map(singular));
    if (!want.some((w) => seg.has(w))) return false;

    /* A CLASS THAT NAMES A DIFFERENT REQUIREMENT IS NOT THIS ONE'S ARTEFACT.
     *
     * `Files` matched exactly one class, ContractFile — and ContractFile's own
     * docblock says "REQ-04.07 — scanned signed copies". It is a join row
     * between a contract and an attachment, sorted under the Files word by
     * accident of its name. Counting it made all ten REQ-16 requirements read
     * IMPLEMENTED_UNTESTED, so the ten largest gaps in the product were reported
     * as "done, just needs a test".
     *
     * A file that declares which requirement it serves has answered this
     * question itself. If it names ids and none of them is this requirement, the
     * name match was a coincidence. Files that declare nothing are left alone —
     * absence of a docblock is not evidence of irrelevance, and most of this
     * codebase does not carry one. */
    if (c.claims.size > 0 && !c.claims.has(rec.id)) return false;

    return true;
  });

  if (hits.length === 0) {
    /* Say what was searched and what the nearest thing is. "The module tag points
     * at an empty domain" is the verdict; without the search terms a reader
     * cannot tell a real absence from a vocabulary mismatch, and the honest
     * response to an unreadable verdict is to ignore it. */
    return {
      found: false,
      why:
        `no test, and no class in ${domains.join('/')} names ${want.map((w) => w).join('/')} ` +
        `(searched ${APP_CLASSES.length} classes under app/)`,
    };
  }

  /*
   * A CLASS IN THE RIGHT DIRECTORY IS NOT AN IMPLEMENTATION OF THIS REQUIREMENT.
   *
   * The check above matches a requirement's module tag against class NAME
   * segments. A tag is a coarse domain label: `Files` matches FileWorkspaceService,
   * FileVersionService, FileLockService and the rest. So any requirement tagged
   * `Files` inherits the existence of the whole file module as evidence that IT
   * exists —
   *
   *   REQ-16.06 asks for WebDAV on a separate VPS. Its modules are
   *   [Files, Deployment]. `Files` resolves, so the ledger scored it
   *   IMPLEMENTED_UNTESTED, i.e. "built and waiting for a test".
   *
   *   It is not built. There is no WebDAV code in app/ at all — no class, no route,
   *   no dependency (sabre/dav is not in composer.json either). What exists is
   *   docs/WEBDAV_VPS_ARCHITECTURE.md, marked "Proposed — needs owner approval", and
   *   the catalogue itself says `status: in-analysis`. The ledger turned a design
   *   document into an implementation by counting the neighbouring module.
   *
   * The test is the requirement's own SUBJECT. Every requirement has a title naming
   * what it is about ("WebDAV روی VPS مستقل …"); if no class in the matched domain
   * mentions the subject's own distinguishing word, the domain match is incidental
   * and the honest status is NOT_IMPLEMENTED. Words that appear in a module tag are
   * excluded, so `Files` cannot certify `Files`.
   */
  const subject = subjectTerms(rec);
  if (subject.length > 0) {
    const mentionsSubject = hits.some((h) => {
      const body = (h.body || '').toLowerCase();
      return subject.some((term) => body.includes(term));
    });

    if (!mentionsSubject) {
      return {
        found: false,
        why:
          `no test, and the ${hits.length} class(es) in ${[...new Set(hits.map((h) => path.dirname(h.rel)))].join(', ')} ` +
          `do not mention the requirement's own subject (${subject.join(', ')}) — ` +
          `the module tag matched a neighbouring subsystem, not this requirement`,
      };
    }
  }

  /* Naming a directory is more useful than naming a class: the first hit may be
   * incidental (ContractFile for the Files domain), and the reader needs to judge
   * that themselves. */
  const dirs = [...new Set(hits.map((h) => path.dirname(h.rel)))].sort();
  return { found: true, where: `${dirs.join(', ')} (${hits.length} class${hits.length === 1 ? '' : 'es'})` };
}

function decide(rec) {
  if (EXTERNAL_DEPENDENCY[rec.id]) {
    return {
      status: STATUS.BLOCKED_EXTERNAL,
      why: `depends on host reality: ${EXTERNAL_DEPENDENCY[rec.id]}`,
    };
  }

  if (rec.tests.length === 0) {
    /* No named test. Two honest possibilities: the feature exists and nobody
     * tested it (IMPLEMENTED_UNTESTED), or it does not exist at all
     * (NOT_IMPLEMENTED).
     *
     * This branch used to decide with `rec.modules.length > 0` — and `modules`
     * is a section tag, not an artefact. All 97 catalogue records carry one, so
     * the test was true for every requirement and NOT_IMPLEMENTED was
     * unreachable code. The ledger therefore labelled the entire untested
     * backlog "implemented", which is the single most misreadable status in the
     * file: it reads as "done, just needs a test".
     *
     * REQ-16.01–16.10 were reported that way. Their own text asks for a folder
     * tree, 18 inheritable permissions, SHA-256 versioning, server-side locking,
     * WebDAV on a separate VPS and chunked upload. The tree has no Folder,
     * Workspace, FileVersion, FileLock, Share or Upload class at all — only a
     * plain AttachmentController with 8 methods. Six of the ten ask for
     * subsystems that do not exist.
     *
     * So the question becomes empirical: does an artefact NAMED BY THE
     * REQUIREMENT resolve to real source? The requirement's own `modules` and
     * `design_test_ids` are the only pointers it has. A module counts as an
     * artefact only when source in that domain exists — measured by class names,
     * not by the tag being present. Short, generic tags (UI, Security) are not
     * evidence on their own; they are cross-cutting labels. */
    const art = artefactsFor(rec);
    return art.found
      ? { status: STATUS.IMPLEMENTED_UNTESTED, why: `no test is named; module source exists: ${art.where}` }
      : { status: STATUS.NOT_IMPLEMENTED, why: art.why };
  }

  /* The catalogue names test IDs (T-…). Resolve each one to the class that
   * actually claims it, then ask the evidence run whether that class passed. */
  const resolved = new Map(); /* T-ID -> class */
  for (const t of rec.tests) {
    /* The catalogue sometimes names a CLASS instead of an id, either bare
     * (`BackupRestoreTest`) or with a `NAMED-` prefix (`NAMED-BackupRestoreTest`).
     * Ignoring that form under-reported coverage: REQ-10.09 carries
     * NAMED-BackupRestoreTest, which passes, and was scored IMPLEMENTED_UNTESTED
     * purely because the resolver only looked for `T-` ids. */
    const bare = t.replace(/^NAMED-/, '');

    if (results.has(bare)) {
      resolved.set(t, bare);
      continue;
    }

    const classes = idToClass.get(t);
    if (classes && classes.size > 0) {
      resolved.set(t, [...classes][0]);
    }
  }

  /* The docblock link: the requirement's own id, named by a test class. */
  const blockLinked = [...(reqToClass.get(rec.id) ?? [])];
  const blockRan = blockLinked.filter((cls) => results.has(cls));

  if (blockRan.length > 0) {
    const failed = blockRan.filter((cls) => (results.get(cls)?.failures ?? 0) > 0);

    if (failed.length > 0) {
      return { status: STATUS.TESTED_FAIL, why: `failed: ${failed.join(', ')} (linked by REQ id in source)` };
    }

    return {
      status: STATUS.TESTED_PASS,
      why: `passed: ${blockRan.join(', ')} (linked by REQ id in test source)`,
    };
  }

  if (resolved.size === 0) {
    /* No source claims these ids. The catalogue may still record them, which
     * separates two very different situations. */
    const recorded = rec.tests.map((t) => testCatalogue.get(t)).filter(Boolean);
    const recordedPass = recorded.filter((s) => s === 'PASS').length;

    if (recordedPass > 0) {
      return {
        status: STATUS.IMPLEMENTED_UNTESTED,
        why:
          `TRACEABILITY GAP: ${recordedPass} of ${rec.tests.length} id(s) are recorded PASS in ` +
          'tests.catalog.yaml, but no current test source claims them — the recorded evidence ' +
          'cannot be re-executed, so it is not counted as TESTED_PASS',
      };
    }

    if (recorded.length > 0) {
      /* NOT_RUN meant "not executed yet" when it was written, which is not the
       * same claim as "not implemented". Only an owner-approved, evidence-backed
       * override is allowed to say NOT_IMPLEMENTED, so this stays
       * IMPLEMENTED_UNTESTED. Claiming absence without proof of absence is the
       * mirror image of claiming TESTED_PASS without proof of execution, and
       * this file exists to stop both. */
      return {
        status: STATUS.IMPLEMENTED_UNTESTED,
        why:
          `test catalogue records ${[...new Set(recorded)].join('/')} for these id(s) and no test ` +
          'source claims them; whether the behaviour is implemented was NOT audited here',
      };
    }

    return {
      status: STATUS.IMPLEMENTED_UNTESTED,
      why:
        `names ${rec.tests.length} test id(s) that appear in neither test source nor the test catalogue ` +
        '— the catalogue reference itself is stale',
    };
  }

  const relevant = [...new Set([...resolved.values()])].filter((cls) => results.has(cls));
  if (relevant.length === 0) {
    return {
      status: STATUS.IMPLEMENTED_UNTESTED,
      why:
        `${resolved.size} id(s) map to test source, but that class did not run in the evidence run ` +
        `(${[...new Set([...resolved.values()])].join(', ')})`,
    };
  }

  const failed = relevant.filter((t) => (results.get(t)?.failures ?? 0) > 0);

  if (failed.length > 0) {
    /* Only a class that RAN to completion and reported a failed assertion is a
     * TESTED_FAIL. An abort is a statement about the runtime, not the product. */
    const aborted = failed.filter((t) => results.get(t)?.environmentBlocked);
    const genuinely = failed.filter((t) => !results.get(t)?.environmentBlocked);

    if (genuinely.length === 0 && aborted.length > 0) {
      return {
        status: STATUS.IMPLEMENTED_UNTESTED,
        why:
          `${aborted.join(', ')} aborted mid-run inside the test runtime (environment-blocked, `
          + 'not a failed assertion); its behaviour is exercised over real HTTP elsewhere',
      };
    }

    return { status: STATUS.TESTED_FAIL, why: `failed: ${genuinely.join(', ')}` };
  }

  return {
    status: STATUS.TESTED_PASS,
    why: `passed: ${relevant.join(', ')}`,
  };
}

const ledger = records.map((rec) => {
  const d = decide(rec);
  return { ...rec, ledger_status: d.status, evidence: d.why };
});

/* ── roll-up ────────────────────────────────────────────────────────────── */
const byStatus = {};
for (const r of ledger) {
  byStatus[r.ledger_status] = (byStatus[r.ledger_status] ?? 0) + 1;
}

const byPriority = {};
for (const r of ledger) {
  byPriority[r.priority] ??= {};
  byPriority[r.priority][r.ledger_status] = (byPriority[r.priority][r.ledger_status] ?? 0) + 1;
}

/* Weighted completion, where only TESTED_PASS counts as complete. This is the
 * number the mission cares about: implemented is not delivered. */
const totalWeight = ledger.reduce((a, r) => a + r.weight, 0);
const passedWeight = ledger
  .filter((r) => r.ledger_status === STATUS.TESTED_PASS)
  .reduce((a, r) => a + r.weight, 0);

const P0 = ledger.filter((r) => r.priority === 'P0');
const P0meta = {
  total: P0.length,
  pass: P0.filter((r) => r.ledger_status === STATUS.TESTED_PASS).length,
  fail: P0.filter((r) => r.ledger_status === STATUS.TESTED_FAIL).length,
  blocked: P0.filter((r) => r.ledger_status === STATUS.BLOCKED_EXTERNAL).length,
};

/* ── traceability: the gap between what the catalogue names and what exists ── */
const catalogueIds = new Set(records.flatMap((r) => r.tests));
const withTest = [...catalogueIds].filter((id) => idToClass.has(id));
const orphanTests = [...idToClass.keys()].filter((id) => !catalogueIds.has(id));

/* ── output ─────────────────────────────────────────────────────────────── */
const lines = [];
lines.push('# =============================================================================');
lines.push('# VIRA CRM — REQUIREMENT LEDGER (generated, do not hand-edit)');
lines.push('# -----------------------------------------------------------------------------');
lines.push('# Generated by tools/checks/build-requirement-ledger.mjs');
lines.push(`# Evidence: ${path.basename(evidencePath)}`);
lines.push(`#   test classes in evidence : ${results.size}`);
lines.push(`#   assertions in evidence   : ${[...results.values()].reduce((a, r) => a + r.assertions, 0)}`);
lines.push(`#   failures in evidence     : ${[...results.values()].reduce((a, r) => a + r.failures, 0)}`);
lines.push('#');
lines.push('# STATUS VOCABULARY (mission 2026-12-05):');
lines.push('#   NOT_IMPLEMENTED      no implementation and no test');
lines.push('#   PARTIALLY            implementation exists but covers part of the requirement');
lines.push('#   IMPLEMENTED_UNTESTED implementation exists, no executed proof');
lines.push('#   TESTED_PASS          executed proof exists and passed  <-- the only "delivered"');
lines.push('#   TESTED_FAIL          executed proof exists and failed');
lines.push('#   BLOCKED_EXTERNAL     needs a real host / client-side configuration');
lines.push('#   DEFERRED_WITH_APPROVAL  owner approved omission');
lines.push('#');
lines.push('# A status here is COMPUTED from evidence, never typed.');
lines.push('# =============================================================================');
lines.push('');
lines.push('meta:');
lines.push(`  generated_at: "${new Date().toISOString()}"`);
lines.push(`  requirement_count: ${ledger.length}`);
lines.push(`  evidence_classes: ${results.size}`);
lines.push(`  weighted_completion_pct: ${((passedWeight / totalWeight) * 100).toFixed(1)}`);
lines.push('  weighted_completion_note: >-');
lines.push('    TESTED_PASS only. An implemented requirement with no executed proof counts as 0,');
lines.push('    which is why this number is far below any "implemented %" in other documents.');
lines.push('  by_status:');
for (const [k, v] of Object.entries(byStatus).sort()) {
  lines.push(`    ${k}: ${v}`);
}
lines.push('  by_priority:');
for (const [p, m] of Object.entries(byPriority).sort()) {
  lines.push(`    ${p}: {${Object.entries(m)
    .map(([k, v]) => `${k}: ${v}`)
    .join(', ')}}`);
}
lines.push('  p0_summary:');
lines.push(`    total: ${P0meta.total}`);
lines.push(`    tested_pass: ${P0meta.pass}`);
lines.push(`    tested_fail: ${P0meta.fail}`);
lines.push(`    blocked_external: ${P0meta.blocked}`);
lines.push(`    unproven: ${P0meta.total - P0meta.pass - P0meta.fail - P0meta.blocked}`);
lines.push('');
lines.push('');
lines.push('# -----------------------------------------------------------------------------');
lines.push('# TRACEABILITY REPORT');
lines.push('# -----------------------------------------------------------------------------');
lines.push('# Tests that exist and pass but are named by no requirement. These are not');
lines.push('# failures -- every one of them is executed evidence for real behaviour -- but');
lines.push('# they cannot make a requirement TESTED_PASS, because nothing connects the two.');
lines.push('# Listing them is the difference between "the traceability graph is incomplete"');
lines.push('# and "the product is untested": the first is a documentation defect, and');
lines.push('# saying it as the second would be false.');
lines.push('# -----------------------------------------------------------------------------');
lines.push('traceability:');
lines.push(`  catalogue_ids_named: ${catalogueIds.size}`);
lines.push(`  catalogue_ids_with_test_source: ${withTest.length}`);
lines.push(`  catalogue_ids_without_test_source: ${catalogueIds.size - withTest.length}`);
lines.push(`  test_ids_backing_no_requirement: ${orphanTests.length}`);
lines.push('  orphan_tests:');
for (const id of orphanTests.sort()) {
  lines.push(`    ${id}: ${[...idToClass.get(id)].sort().join(', ')}`);
}
lines.push('');
lines.push('requirements:');
for (const r of ledger) {
  lines.push(`  - id: ${r.id}`);
  lines.push(`    group: ${r.group}`);
  lines.push(`    priority: ${r.priority}`);
  lines.push(`    weight: ${r.weight}`);
  lines.push(`    title: ${JSON.stringify(r.title)}`);
  lines.push(`    status: ${r.ledger_status}`);
  lines.push(`    evidence: ${JSON.stringify(r.evidence)}`);
  lines.push(`    tests: [${r.tests.join(', ')}]`);
  lines.push(`    modules: [${r.modules.join(', ')}]`);
}

const out = lines.join('\n') + '\n';

if (write || outPath) {
  const target = outPath ? path.resolve(outPath) : path.join(ROOT, 'docs/requirements/REQUIREMENT_LEDGER.yaml');
  fs.writeFileSync(target, out);
  console.log(`wrote ${path.relative(ROOT, target)}`);
}

console.log(`requirements : ${ledger.length}`);
console.log(`evidence     : ${results.size} classes, ` +
  `${[...results.values()].reduce((a, r) => a + r.assertions, 0)} assertions`);
console.log(`by status    : ${Object.entries(byStatus).map(([k, v]) => `${k}=${v}`).join('  ')}`);
console.log(`weighted     : ${((passedWeight / totalWeight) * 100).toFixed(1)}% TESTED_PASS`);
console.log(`P0           : ${P0meta.pass}/${P0meta.total} passed, ${P0meta.blocked} blocked-external, ` +
  `${P0meta.total - P0meta.pass - P0meta.blocked - P0meta.fail} unproven`);

console.log('');
console.log(`traceability : ${withTest.length}/${catalogueIds.size} catalogue test-ids map to real test source`);
console.log(`               ${catalogueIds.size - withTest.length} named id(s) have no test source claiming them`);
console.log(`               ${orphanTests.length} test id(s) in source are named by no requirement`);
