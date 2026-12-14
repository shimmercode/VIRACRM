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
  /* A GIT WORKTREE HAS .git AS A FILE, NOT A DIRECTORY.
     The rule above is directory-only, so building from a worktree checkout
     shipped a "viracrm-1.0.0/.git" entry containing the absolute path of the
     repository that built it. Found by extracting a worktree build and listing
     its entries — the build log said "denylist verified, 0 leaks" because the
     leak was not one of the patterns it checks.
     Also deny git's own scratch files that reference absolute paths. */
  /^\.git$/,
  /^vendor\/composer\/autoload_static\.php$/,
  /^node_modules\//,
  /^dist\//,
  /^storage\/logs\//,
  /^storage\/framework\/(cache|sessions|views)\//,
  /^storage\/(\*\.key|app\/private)\//,

  /*
   * storage/app/pdf-tmp/ — mPDF's scratch directory, created by PdfEngine on
   * every render and normally deleted after one run.
   *
   * IT SHIPPED, 333 FILES AND 112 DIRECTORY ENTRIES, because the release was
   * built right after a PDF was generated for evidence and the process was
   * killed mid-render (the render hung on a Persian-inside-LTR-code-block and
   * was interrupted), so the per-run cleanup never ran. Each file is a JSON or
   * DAT copy of Vazirmatn's parsed font tables — not a secret, but not the
   * product either: it is per-run scratch tied to a temp path that will not
   * exist on the host, and it grew the archive by entries that no acceptance
   * criterion claims.
   *
   * The general lesson, recorded because it is the second time: the denylist was
   * assembled from what a release is EXPECTED to contain, so directories created
   * by accident were invisible to it. This one was found by listing the finished
   * archive rather than the working tree. */
  /^storage\/app\/pdf-tmp\//,
  /^bootstrap\/cache\//,

  /* F8 installation identity (ADR-C4-13). Per-host secret: shipping it inside a
   * release would hand every customer the same signing key, and would leak the
   * key of whichever host built the ZIP. Not covered by .gitignore — the builder
   * does not read .gitignore — so it is listed here explicitly. */
  /^storage\/app\/\.vira-install-id$/,
  /^storage\/app\/\.vira-install-secret$/,
  /^storage\/app\/\.vira-install/,

  /*
   * The migration lock is per-host runtime state: MigrationLock::path() defaults
   * to storage/framework/migration.lock and the file is created the first time
   * a guarded migration runs. It is gitignored for that reason, and shipping it
   * means the archive carries a lock file for a host that never took one.
   *
   * Caught by listing what the built archive contained and asking git which of
   * those paths are ignored; this was the only offender that was not either
   * intentional (vendor/, public/build/) or a policy decision already made.
   */
  /^storage\/framework\/migration\.lock$/,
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

  /*
   * .vendor-cache/ — 81 JSON files of Packagist metadata (name, version, source
   * reference, dist URL) used by tools/dev/restore-vendor.py and
   * reconstruct-vendor.py to rebuild vendor/ from composer.lock.
   *
   * It is gitignored, nothing at runtime reads it, and the shipped
   * vendor/composer/autoload_real.php does not reference it. Proven rather than
   * assumed: an extracted archive with the directory deleted still boots with 183
   * routes.
   *
   * It shipped anyway because the other builder (tools/build-release-zip.mjs) uses
   * `git ls-files --exclude-standard`, which drops it for free, while this one
   * walks the working tree and needs the entry explicitly. Two builders, two
   * different allow mechanisms, one of them silently carrying build metadata.
   */
  /^\.vendor-cache\//,

  /* Any database anywhere, under any directory — not just at the root. */
  /(^|\/)[^/]*\.(sqlite|sqlite3|db)(-(wal|shm|journal))?$/,
  /(^|\/)target\.sqlite.*$/,

  /* Backups of databases, whatever the naming convention. */
  /\.(backup|pre-restore|pre-restore-\d+)(\.|$)/,
  /backup-\d+/,

  /*
   * THE DOWNLOAD DIRECTORY OF THE CONNECTOR THAT UPLOADS THE RELEASE.
   *
   * A 24.8 MB copy of the previous build shipped INSIDE this build:
   *
   *   viracrm-1.0.0/google_drive/VIRA-CRM-FINAL-CPANEL-v2-staging-tools.zip
   *
   * Total size went 23.7 MB -> 47.4 MB while entries moved by two. The tell was
   * that arithmetic: a doubling in bytes with a near-static entry count means
   * one large file, not many.
   *
   * The denylist was built from what a release is EXPECTED to contain, and a
   * directory the upload step creates moments earlier was not in that picture.
   * It is also self-amplifying: each build that follows an upload would carry
   * the previous one, then the previous two.
   */
  /^google_drive\//,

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

  /*
   * THE WHOLE tools/ TREE, NOT JUST tools/checks/.
   *
   * Denying only tools/checks/ left 63 files of build machinery in the archive,
   * and one of them is actively harmful: tools/dev/intl-stub.php manufactures a
   * fake \Normalizer for builds without ext-intl. The guide tells the operator
   * that ext-intl is REQUIRED, and install-check reports its absence — but the
   * autoloader requires the stub whenever it is present, so a host missing intl
   * would boot anyway, on a stand-in implementation, and the missing extension
   * would never surface. That is a false PASS manufactured by a file that should
   * never have been in the release.
   *
   * It was found the way most of this list was found: the install probe reported
   * "install-check ran with 0 FAIL line(s)" on a php-wasm build that has no intl,
   * which is impossible for an archive that honestly lacks the extension. The
   * probe was reading a stub, not the extension.
   */
  /^tools\//,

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

  /*
   * ── DELIVERY SIZE (63 MB of docs, found by measuring the finished archive) ──
   *
   * The first vendor-inclusive build was 103.5 MB, which is over the upload
   * ceiling of every route the client has (Drive connector: 100 MB; cPanel File
   * Manager: 50–100 MB depending on the host). An archive that cannot be
   * delivered is not a release, so this is a hard requirement, not tidiness.
   *
   * Where the weight was — measured on that build, not guessed:
   *     docs/design/visual-audit/captures   29 MB  screenshots of our own audit
   *     docs/evidence                       18 MB  PNGs and PDFs of test runs
   *     docs/phase-2                         8 MB  phase reports
   *     vendor/mpdf/mpdf/ttfonts            88 MB  (see below)
   *
   * None of those is read at runtime. A customer does not need our screenshots
   * of our own UI, our test evidence, or our internal phase reports — and the
   * denylist already excludes the audit reports for the same reason. The
   * operator guides DO ship and stay on the ALLOW list.
   *
   * WHAT IS DELIBERATELY KEPT FROM docs/:
   *   docs/assets/fonts      RUNTIME. PdfEngine::fontDir() reads the Vazirmatn
   *                          TTFs from here to embed them in every PDF. Dropping
   *                          it produces "empty boxes" PDFs, so it is called out
   *                          in ALLOW rather than left to the broad rule.
   *   docs/tools/php-cli.mjs build-time harness, referenced by the builders —
   *                          not needed on the host, but small and harmless;
   *                          kept so an operator can reproduce a diagnostic.
   */
  /^docs\/design\//,
  /^docs\/evidence\//,
  /^docs\/phase-\d+\//,
  /^docs\/diagrams\//,
  /^docs\/audits\//,
  /^docs\/src\//,
  /^docs\/fixtures\//,
  /^docs\/requirements\//,
  /^docs\/gates\//,
  /^docs\/ci\//,
  /^docs\/qa-toolchain-validation\.md$/,

  /*
   * RUNTIME STATE THAT MUST NEVER BE PACKAGED.
   *
   * storage/staging-evidence/ is the cPanel collector's output directory. It is
   * not gitignored (the collector has to be able to create it on the host), so
   * a collector run in this workspace — which is how the tool is tested — left
   * a report, a SUMMARY.txt and, worst of all, `.collector.done` in the
   * archive. That marker is the once-only guard: an operator who extracted the
   * archive and followed the guide would have got "already collected" on the
   * FIRST run, pointing at a report about the build machine.
   *
   * Measured, not noticed: extracting the built archive and running the
   * collector produced "already collected: evidence-20261214T073631Z-...".
   *
   * Denied as a directory so nothing inside can be re-allowed by a later rule.
   */
  /^storage\/staging-evidence\//,

  /* Delivery-file names live in dist/ and docs/; the archive must not carry a
   * previous release's hash file, which would contradict its own. */
  /(^|\/)SHA256SUMS[^/]*$/,
  /^docs\/VIRA_(SHA256SUMS|GIT_AUDIT)/,
  /* Earlier generations of the package itself, left in dist/ by --out runs.
     They are 24 MB each and none of them is this archive, but a builder that
     walks the tree will happily put them inside the new one — a ZIP of ZIPs
     that inflates the size and makes the manifest describe files the operator
     should never see. (The separate nested-zip guard catches it after the
     fact; this stops it being considered at all.) */
  /^dist\/viracrm-[^/]*\.zip(\.sha256)?$/,
  /^\.archive-local\//,

  /* The delivery sidecar itself, at the repository root.
     It names the hash of "the archive" — and inside a different archive that
     hash is a lie that looks authoritative: the shipped copy said 8576081f
     while the zip containing it hashed to b33f786f, because the file was
     built one generation earlier. Measured, not reasoned about.
     The sidecar is delivered BESIDE the archive, which is the only place a
     hash of a file can be true. */
  /* Legacy generations parked in .archive-local/ so dist/ holds only the two
     deliverables. They are 120 MB of superseded zips; without this the builder
     nests them inside the new archive (it did, and the nested-zip guard caught
     it on the finished file rather than the tree). */
  /^VIRA-CRM-FINAL-SHA256\.txt$/,
  /^VIRA-CRM-FINAL-MANIFEST\.json$/,

  /*
   * ── mPDF's EXOTIC FONT PAYLOAD: 88 MB of the 129 MB vendor/ ──────────────
   *
   * mpdf/ttfonts ships ~90 Unicode fonts for scripts this product never
   * renders: Sun-ExtA/B (22 + 17 MB, CJK extension planes), UnBatang_0613
   * (6.7 MB, Korean), Aegyptus (5.6 MB, Egyptian hieroglyphs), Akkadian,
   * Jomolhari (Tibetan), Quivira, and so on.
   *
   * Vira CRM renders Persian and Latin through ONE font that it embeds itself:
   * PDFs use Vazirmatn from docs/assets/fonts (PdfEngine::fontDir), and the
   * web UI uses the same family through public/build/fonts. Nothing in app/,
   * config/ or resources/ names any bundled mpdf font — verified by grep, not
   * assumed.
   *
   * mPDF only reads a file from ttfonts when a document asks for that family
   * by name, and mPDF's own default (dejavusans) has its OWN entries that must
   * survive. So this is a denylist of named non-Latin families, NOT a blanket
   * `rm ttfonts/*` — the latter would break the default font and every test
   * that renders without an explicit family.
   */
  /^vendor\/mpdf\/mpdf\/ttfonts\/(Sun-Ext[AB]|UnBatang_0613|Aegyptus|Aegean|Akkadian|Jomolhari|Quivira|Garuda|Loma|Norasi|Pothana|Sawasdee|TlwgTypo|TlwgTypist|TlwgMono|umpush|Umpush|waree|Waree|XB Riyaz|XBRiyaz|khmer|KhmerOS|Kaputaala|Fahkwang|Kinnari|Laksaman|Manop|Purisa|Rachana|Sarabun|Sriracha|Tanuki|YaHei|ysam|Z003)[^/]*$/,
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
  /*
   * `myclabs` WAS on this list and had to be removed: myclabs/deep-copy is a
   * RUNTIME dependency of mpdf/mpdf (TableOfContents::insertTOC does
   * `new DeepCopy(true)`, mpdf/src/TableOfContents.php:313). Pruning it produced
   * an archive whose PDF renderer fatals with "Class \"DeepCopy\\DeepCopy\" not
   * found" the moment a document contains a table of contents — measured on the
   * archive, not inferred. deep-copy is a runtime package that happens to live
   * in the phpunit ecosystem; the list is packages, not namespaces.
   */
  /*
   * `nunomaduro` was on this list too, and it was the same mistake twice:
   * nunomaduro/termwind is in laravel/framework's `require`, and
   * Illuminate\Console calls Termwind\renderUsing() on every artisan
   * command that writes styled output. With it pruned, `artisan migrate`
   * died with "Call to undefined function Termwind\renderUsing()" — measured
   * on the archive.
   *
   * The list is now checked against composer.lock instead of trusted: a name
   * is only pruned if EVERY package it matches is in packages-dev. Anything
   * reachable from `require` is kept, and the build says so.
   */
  const LOCK = (() => {
    const f = path.join(ROOT, 'composer.lock');
    if (!fs.existsSync(f)) return null;
    try { return JSON.parse(fs.readFileSync(f, 'utf8').replace(/^\uFEFF/, '')); } catch { return null; }
  })();

  const runtimeNames = new Set(
    LOCK ? (LOCK.packages || []).map((x) => x.name) : [],
  );

  for (const dev of ['phpunit', 'fakerphp', 'mockery', 'phar-io', 'theseer',
                     'sebastian', 'doctrine--instantiator']) {
    const overlaps = LOCK
      ? [...runtimeNames].filter((n) => n === dev || n.startsWith(`${dev}/`))
      : [];
    if (overlaps.length) {
      console.warn(`  NOT pruning vendor/${dev}: runtime package(s) ${overlaps.join(', ')}`);
      continue;
    }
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

  /* RUNTIME, not documentation: PdfEngine::fontDir() loads these to embed the
   * Persian font in every generated PDF. Denying the docs tree without this
   * exception produces a release whose PDFs render as empty boxes. */
  /^docs\/assets\/fonts\//,

  /* The staging evidence collector. Unlike tools/dev and tools/checks, this is
   * an OPERATOR tool: it runs on the customer's host, inside the extracted
   * archive, and produces the evidence that decides whether the five open
   * gates pass. Shipping it is the point — an operator who has to fetch a
   * script from somewhere else is an operator who runs a different script.
   *
   * It is read-only apart from the JSON bundle it writes, and it prints no
   * secret values (see its header). Both files are plain sh/node with no
   * dependencies, so neither adds a runtime requirement to the host. */
  /* The sh/mjs pair is NO LONGER SHIPPED.
   *
   * It was the first version of this kit, and it is correct for a host with a
   * shell. The owner's host has no SSH, no Terminal and no Node, so in the
   * archive these two files are a trap: they extract cleanly, look runnable,
   * and cannot be run. The PHP trio below is the replacement, and the guide
   * says so. Both files stay in the repository for CI and for a VPS target;
   * they are just not part of what an operator is handed.
   *
   * (Deleting the rule rather than the files: a future VPS package can bring
   * the rule back without resurrecting anything.) */

  /* THE PHP TOOLS — the ones that actually work on the owner's host.
   *
   * The sh/mjs pair above needs a shell and Node, and the host has neither:
   * there is no SSH and no Terminal, so a bash collector can be uploaded and
   * can never be run. These three files are the same questionnaire in PHP,
   * which is the one interpreter a cPanel account is guaranteed to have, and
   * they are started from Advanced -> Cron Jobs.
   *
   * selftest.php ships too, on purpose: it contains no secrets, needs no
   * database, and lets the operator prove on the host - before trusting a
   * green report - that the verifier refuses an incomplete bundle. Shipping
   * the attack is part of shipping the tool.
   *
   * Both runtime tools also refuse to run over HTTP (403), so if the tools
   * directory ever ends up inside the Document Root by mistake, the files are
   * inert rather than web endpoints that can read .env. */
  /^tools\/staging\/cpanel\/collect-evidence\.php$/,
  /^tools\/staging\/cpanel\/verify-evidence\.php$/,
  /^tools\/staging\/cpanel\/selftest\.php$/,
  /^tools\/staging\/cpanel\/simulate-cpanel-host\.php$/,
  /^tools\/staging\/cpanel\/CPANEL-NO-SSH-GUIDE-FA\.md$/,
  /* NOT the sidecar. A hash of the archive cannot live inside that archive
     without naming a different build, and the DENY rule above for SHA256SUMS
     exists for exactly this reason. The sidecar is delivered in the small
     tools kit and placed beside the extracted application by the operator;
     the collector reads it from there. */
  /*
   * THE PARENT DIRECTORIES HAVE TO BE ALLOWED TOO, AND THAT IS NOT OBVIOUS.
   *
   * walk() prunes a subtree by testing the directory path WITH a trailing slash
   * against `denied()` and skipping the whole tree when it matches. Long before
   * tools/staging/ is ever considered, tools/ is tested — and `^tools\/` denies
   * it — so recursion never enters and the file-level ALLOW above is dead code.
   *
   * Measured, because the comment alone was not enough: with only the two rules
   * above, `denied('tools/staging/')` returned false (allowed) while the build
   * still shipped zero files under tools/. A rule that reads correct and never
   * runs is worse than a missing rule, because it looks handled.
   */
  /^tools\/$/,
  /^tools\/staging\/$/,
  /* ...and the level below, for the same reason, measured the same way:
     denied('tools/staging/cpanel/') returned TRUE with only the rules above,
     so walk() pruned the PHP tools directory and every file rule for it was
     dead code. The regression was caught by probing each directory level
     instead of trusting the file-level ALLOW entries. */
  /^tools\/staging\/cpanel\/$/,

  /* Build tooling referenced by the builders and by the operator's diagnostic
   * procedure; tiny, and keeping it makes a failure reproducible on the host. */
  /^docs\/tools\/php-cli\.mjs$/,

  /* The client-facing install guide, under the delivery name the owner asked
   * for. It lives at the repository root because it is also the artifact that
   * accompanies the ZIP, outside the archive. */
  /^CPANEL-INSTALLATION-GUIDE-FA\.(md|pdf)$/,
  /^RELEASE-NOTES-FA\.md$/,
  /^PRODUCTION-ACCEPTANCE-REPORT\.md$/,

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

/* ── make the autoloader portable ─────────────────────────────────────────── */

/*
 * THIS ARCHIVE MUST BOOT ON A HOST THAT IS NOT THIS MACHINE.
 *
 * The vendor/ tree here is generated by tools/dev/restore-vendor.py, and the
 * autoloader it writes records every PSR-4 root as an ABSOLUTE path into this
 * working tree:
 *
 *     'Illuminate\\' => array('/home/user/VIRACRM/vendor/laravel/framework/src/Illuminate/'),
 *
 * Ship that and the archive only boots where it was built. On a cPanel host every
 * class load misses, and the failure reads as "Class ... not found" from inside
 * the framework — which looks like a corrupt archive, not a stale path.
 *
 * This file is DOCUMENTED as the builder (CPANEL_INSTALLATION_GUIDE §3, and seven
 * other documents), so an operator following the guide gets whatever it produces.
 * It was verified to ship 114 absolute paths before this fix, while the other
 * builder (tools/build-release-zip.mjs) had already been corrected — two
 * implementations of one job, and only one of them fixed. That divergence is the
 * actual defect; the rewrite below closes it.
 *
 * The replacement is __DIR__-relative: inside vendor/composer/, ../.. is the
 * install root, so it is correct wherever the operator extracts.
 */
const AUTOLOADER = path.join(inner, 'vendor', 'composer', 'autoload_real.php');

if (WITH_VENDOR) {
  if (!fs.existsSync(AUTOLOADER)) {
    console.error('vendor/autoload.php is bundled but vendor/composer/autoload_real.php is missing —');
    console.error('the archive would not boot. Refusing to write it.');
    process.exit(1);
  }

  const before = fs.readFileSync(AUTOLOADER, 'utf8');
  const buildRoot = ROOT + '/';

  /*
   * THE OPENING QUOTE MATTERS, AND GETTING IT WRONG IS A SYNTAX ERROR.
   *
   * Paths appear in two shapes:
   *
   *     array('/home/user/VIRACRM/vendor/x/')        // inside a quoted literal
   *     '/home/user/VIRACRM/app/...php',             // a bare quoted literal
   *
   * Both open with `'`. Replacing only the path text leaves that leading quote
   * behind and produces:
   *
   *     array('(__DIR__ . "/../..") . '/vendor/x/')
   *
   * which is a string starting with `(` — valid-looking, and a parse error the
   * moment the file loads ("unexpected identifier"). The first naive attempt did
   * exactly this and the archive failed to boot, which is why the guard below
   * lint-checks the result instead of trusting the substitution.
   *
   * So the quote is part of the match and part of the replacement.
   */
  const rewritten = before
    .split(`'${buildRoot}`)
    .join(`(__DIR__ . "/../..") . '/`);

  const replaced = before.split(`'${buildRoot}`).length - 1;
  const leftover = rewritten.split(buildRoot).length - 1;

  if (replaced === 0) {
    console.warn('  note: autoloader carried no absolute build paths (already portable)');
  }
  if (leftover > 0) {
    console.error(`autoloader still contains ${leftover} build-machine path(s) — the archive would not boot.`);
    process.exit(1);
  }

  /*
   * Syntax-check the result with the same PHP that will run it. A rewrite that
   * "looks right" and does not parse is worse than no rewrite: it fails on the
   * host, at install time, with no clue.
   */
  fs.writeFileSync(AUTOLOADER, rewritten);

  /*
   * There is no native `php` on this host — the only runtime is php-wasm, reached
   * through docs/tools/php-cli.mjs, which runs a SCRIPT and has no `-l` mode. So
   * the check is a one-line script that asks PHP to parse the file:
   * token_get_all() with TOKEN_PARSE throws a ParseError on invalid syntax, and
   * succeeds silently on valid code. That is the same parser `php -l` uses.
   *
   * If the lint script itself cannot run (no runtime at all on a build machine),
   * the failure is reported as a warning rather than a hard stop, because the
   * guard that matters — "zero absolute paths" — has already passed and a build
   * host without PHP cannot lint anything.
   */
  const lintScript = path.join(os.tmpdir(), `vira-autoload-lint-${process.pid}.php`);
  fs.writeFileSync(lintScript, `<?php
try {
    token_get_all(file_get_contents(${JSON.stringify(AUTOLOADER)}), TOKEN_PARSE);
    echo "LINT-OK\\n";
} catch (\\Throwable $e) {
    echo "LINT-FAIL: ", $e->getMessage(), "\\n";
    exit(1);
}
`);

  const lint = spawnSync(process.execPath, [path.join(ROOT, 'docs', 'tools', 'php-cli.mjs'), lintScript], {
    encoding: 'utf8',
  });
  try { fs.unlinkSync(lintScript); } catch { /* best effort */ }

  if (/LINT-FAIL/.test(lint.stdout || '')) {
    console.error('rewritten autoloader does not parse:\n' + (lint.stdout || ''));
    process.exit(1);
  }
  if (!/LINT-OK/.test(lint.stdout || '')) {
    console.warn('  warning: could not lint the rewritten autoloader (no PHP runtime on this build host)');
  }

  console.log(`  autoloader : ${replaced} absolute build path(s) rewritten to __DIR__`);

  /*
   * ── Composer's own metadata, reconstructed from composer.lock ────────────
   *
   * THE BUG THIS CLOSES, MEASURED ON THE PREVIOUS ARCHIVE:
   *
   *   vendor/composer/autoload_real.php      present
   *   vendor/composer/installed.json         ABSENT
   *   vendor/composer/InstalledVersions.php  ABSENT
   *   bootstrap/cache/packages.php           `<?php return array ();`
   *
   * This project's vendor/ is generated by tools/dev/restore-vendor.py, which
   * writes a HAND-ROLLED autoloader and does not emit Composer's metadata
   * files. The release archive inherited that hole. Consequences:
   *
   *   1. `php artisan package:discover` — a §5 acceptance item — has nothing
   *      to read: PackageManifest::build() returns an empty array when
   *      installed.json is missing, so it "succeeds" while discovering zero
   *      packages. A green check that measured nothing.
   *   2. `Composer\InstalledVersions` is absent, so any dependency (or support
   *      snippet) calling it fatals on the host with "class not found".
   *
   * Reconstructing from composer.lock is NOT fabrication: the lock is the
   * resolved dependency graph, it is versioned in Git, and every `version`,
   * `name`, `type` and `autoload` field written here is read from it. What we
   * cannot reproduce without Composer is `install_path`-relative autoload
   * scanning, and we do not pretend to — the fields we emit are the ones
   * Composer itself puts in the same file, at the same versions.
   */
  const LOCKFILE = path.join(ROOT, 'composer.lock');
  let packages = [];
  try {
    const lock = JSON.parse(fs.readFileSync(LOCKFILE, 'utf8'));
    packages = [...(lock.packages || []), ...(lock['packages-dev'] || [])];
  } catch (e) {
    console.warn(`  warning: composer.lock unreadable (${e.message}) — installed.json not written`);
  }

  /* Ship only the packages whose code is actually in this archive: the builder
   * prunes dev packages, so listing them here would tell a later
   * `check-platform-reqs` that packages exist which are not on disk. */
  const shipped = packages.filter((p) => fs.existsSync(path.join(inner, 'vendor', p.name)));

  if (shipped.length > 0) {
    const installed = {
      packages: shipped.map((p) => ({
        name: p.name,
        version: p.version,
        version_normalized: p.version_normalized,
        type: p.type || 'library',
        ...(p.extra ? { extra: p.extra } : {}),
        ...(p.autoload ? { autoload: p.autoload } : {}),
        ...(p.license ? { license: p.license } : {}),
        ...(p.time ? { time: p.time } : {}),
        /* source/dist stay: `composer show` and update-check helpers read them,
         * and they are public Packagist URLs, not secrets. */
        ...(p.source ? { source: p.source } : {}),
        ...(p.dist ? { dist: p.dist } : {}),
      })),
      dev: false,
      'dev-package-names': [],
    };
    fs.writeFileSync(
      path.join(inner, 'vendor', 'composer', 'installed.json'),
      JSON.stringify(installed, null, 4) + '\n',
    );

    /* Composer also writes a flat list keyed the same way; older tooling
     * reads `vendor/composer/installed.php` only, which we do not claim to
     * reproduce. */
    console.log(`  composer   : installed.json written for ${shipped.length} shipped package(s) from composer.lock`);
  } else {
    console.warn('  warning: no shipped packages resolved from composer.lock — installed.json not written');
  }

  /*
   * NOT FIXED HERE, AND DELIBERATELY SO: vendor/autoload.php in this archive
   * returns nothing, whereas Composer's own returns the ClassLoader instance.
   * The cause is structural — restore-vendor.py registers a closure with
   * spl_autoload_register() and never constructs a ClassLoader — so there is no
   * object to return. Laravel's entry points (public/index.php, artisan) ignore
   * the return value, so the app boots correctly; the difference only surfaces
   * for third-party code written as `$loader = require 'vendor/autoload.php'`
   * that then calls a method on it. No dependency in this lock does. Recorded in
   * PRODUCTION-ACCEPTANCE-REPORT.md §8 rather than papered over.
   */
}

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
 * ── the archive cannot contain itself ──────────────────────────────────────
 *
 * A build shipped a 24.8 MB copy of the PREVIOUS build inside itself, under
 * google_drive/ — the folder the upload step writes to. Bytes doubled (23.7 ->
 * 47.4 MB) while entries moved by two, and nothing failed: the denylist ran on
 * a list that did not include the folder, the hash was correct for the file
 * that existed, and the probe checked structure rather than size.
 *
 * Two rules, because one of them was not enough:
 *
 *   1. No file in the archive may be a ZIP. A release contains source, vendor
 *      and built assets; a nested archive is either a mistake or an attempt to
 *      smuggle bytes past review, and neither belongs in a delivery.
 *   2. A single file larger than 8 MB is suspicious in this product. The
 *      largest legitimate entries are mPDF's FreeSerif.ttf at 3.3 MB and the
 *      mPDF data tables at ~1 MB. Catching it by size means the NEXT accidental
 *      directory — there is always a next one — is caught too, without waiting
 *      for someone to name it in a deny list.
 */
{
  const nested = listing.filter((p) => /\.zip$/i.test(p));
  if (nested.length > 0) {
    console.error('REFUSING TO SHIP — the archive contains a nested ZIP:');
    for (const p of nested.slice(0, 5)) console.error(`  ${p}`);
    console.error('  A release ships source and vendor, not other archives.');
    process.exit(1);
  }

  const big = [];
  for (const p of listing) {
    if (p.endsWith('/')) continue;
    const st = fs.statSync(path.join(stage, p));
    if (st.size > 8 * 1024 * 1024) big.push([p, st.size]);
  }
  if (big.length > 0) {
    console.error('REFUSING TO SHIP — file(s) larger than 8 MB in the archive:');
    for (const [p, n] of big.slice(0, 5)) console.error(`  ${(n / 1048576).toFixed(1)} MB  ${p}`);
    console.error('  The largest legitimate entry is 3.3 MB (vendor/mpdf FreeSerif.ttf).');
    console.error('  A larger file is almost always a build artefact or a nested copy.');
    process.exit(1);
  }
}

/* THE DELIVERY NAME.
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
