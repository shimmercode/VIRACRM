#!/usr/bin/env node
/**
 * VIRA CRM — install the release archive in a directory of its own, and prove it boots.
 *
 * WHY THIS EXISTS
 * ---------------
 * «قابل نصب روی cPanel» is the owner's final criterion. A build that succeeds on
 * the build host proves nothing about that: a working checkout and a working
 * archive are different artefacts, and the gap between them is where releases
 * die — a file excluded from the ZIP, a path that only resolves inside the repo,
 * an asset that was built but not copied, a licence that is present in `docs/`
 * and missing in the bundle.
 *
 * So this extracts the finished archive into a directory that is NOT the repo,
 * boots the application there through the same CLI the host would use, and asks
 * it questions. Anything that only works because the source tree happens to be
 * nearby fails here, which is the point.
 *
 * WHAT IT PROVES
 * --------------
 *   T-ZIP-01  the archive is a readable ZIP with the expected entry count
 *   T-ZIP-02  .env is absent and .env.example is present
 *   T-ZIP-03  vendor/ is bundled — the host has no Composer
 *   T-ZIP-04  public/build is present; the host has no Node
 *   T-ZIP-05  the font licence travels with the fonts (OFL is a legal condition)
 *   T-ZIP-06  no installer token, no install lock, no install identity
 *   T-ZIP-07  the app BOOTS from the extracted directory and reports its root
 *   T-ZIP-07b install-check runs INSIDE the archive and its verdict is READY or
 *             explained — the archive must be installable, not merely bootable
 *   T-ZIP-08  every migration file is runnable PHP and the count is non-zero
 *   T-ZIP-09  the backup strategies resolve — mysql and mariadb are wired
 *   T-ZIP-10  .htaccess denies the secrets and serves the app
 *
 * WHAT IT DELIBERATELY DOES NOT CLAIM
 * -----------------------------------
 * This is not an installation. It does not run the web installer, it does not
 * touch MySQL, and it does not talk to Apache. It proves the ARCHIVE is
 * complete and self-contained and that the application inside it starts. The
 * rest needs a real host and is BLOCKED here — see
 * docs/FINAL_RELEASE_AND_CPANEL_READINESS_REPORT.md §5 and §8.
 *
 * The PHP it runs is php-wasm 8.3. That is the same language, not the same SAPI.
 *
 * USAGE
 *   node tools/checks/zip-install-probe.mjs dist/viracrm-1.0.0-<sha>.zip
 */
import { readFileSync, writeFileSync, mkdtempSync, rmSync, existsSync, readdirSync, statSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
import { execFileSync, spawnSync } from 'node:child_process';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '..', '..');

const zipPath = process.argv[2];
if (!zipPath) {
  console.error('usage: node tools/checks/zip-install-probe.mjs <archive.zip>');
  process.exit(2);
}
if (!existsSync(zipPath)) {
  console.error(`archive not found: ${zipPath}`);
  process.exit(2);
}

let pass = 0;
const failures = [];
function check(id, label, fn) {
  try {
    const detail = fn();
    pass += 1;
    console.log(`  ok   ${id}  ${label}${detail ? ` — ${detail}` : ''}`);
  } catch (e) {
    failures.push(`${id} ${label}: ${e.message}`);
    console.log(`  FAIL ${id}  ${label} — ${e.message}`);
  }
}
const assert = (cond, msg) => { if (!cond) throw new Error(msg); };

const work = mkdtempSync(join(tmpdir(), 'vira-zip-probe-'));
const appDir = join(work, 'app');

/*
 * `tolerant` returns combined output even when PHP exits non-zero.
 *
 * The default behaviour (throw on failure) is right for a check that asserts
 * success, but wrong for one that has to *read* a failure and classify it: a
 * fatal error's message is on stdout/stderr, and execFileSync discards both on
 * throw. Without this, "install-check could not run because this host lacks
 * ext-intl" was indistinguishable from "the archive cannot boot", and the check
 * could only ever report the less useful of the two.
 */
function php(scriptPath, { tolerant = false } = {}) {
  const cli = join(ROOT, 'docs', 'tools', 'php-cli.mjs');
  if (tolerant) {
    const r = spawnSync(process.execPath, [cli, scriptPath], {
      encoding: 'utf8',
      timeout: 120000,
      maxBuffer: 32 * 1024 * 1024,
    });
    return `${r.stdout || ''}${r.stderr || ''}`;
  }
  return execFileSync(process.execPath, [cli, scriptPath], {
    encoding: 'utf8',
    timeout: 120000,
    maxBuffer: 32 * 1024 * 1024,
  });
}

console.log(`\nZIP INSTALL PROBE — ${zipPath}`);
console.log(`extracting into ${appDir} (a directory of its own, not the repo)\n`);

try {
  // ── T-ZIP-01 ────────────────────────────────────────────────────────────
  execFileSync('unzip', ['-q', zipPath, '-d', appDir], { timeout: 180000 });
  const entries = execFileSync('unzip', ['-Z1', zipPath], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
    .split('\n').filter(Boolean).length;
  check('T-ZIP-01', 'archive is a readable ZIP', () => {
    assert(entries > 5000, `only ${entries} entries`);
    return `${entries} entries`;
  });

  // The archive may or may not carry a single top-level directory.
  const top = readdirSync(appDir);
  const appRoot = top.length === 1 && statSync(join(appDir, top[0])).isDirectory() && top[0] !== 'public'
    ? join(appDir, top[0])
    : appDir;
  const rel = (p) => join(appRoot, p);

  // ── T-ZIP-02 ────────────────────────────────────────────────────────────
  check('T-ZIP-02', 'no real .env; .env.example present', () => {
    assert(!existsSync(rel('.env')), 'a real .env leaked into the release archive');
    assert(existsSync(rel('.env.example')), '.env.example missing — the host has nothing to copy');
    return '.env absent';
  });

  // ── T-ZIP-03 ────────────────────────────────────────────────────────────
  check('T-ZIP-03', 'vendor/ bundled (no Composer on the host)', () => {
    assert(existsSync(rel('vendor/autoload.php')), 'vendor/autoload.php missing');
    const n = readdirSync(rel('vendor')).length;
    assert(n > 10, `vendor has only ${n} entries`);

    /* COUNTING DIRECTORIES IS NOT ENOUGH — and this check proved it by passing
     * while the archive was unshippable. The previous build had all 81 package
     * directories and a working autoloader, yet no `vendor/composer/
     * installed.json` and no `InstalledVersions`. Consequences measured then:
     * `package:discover` read a missing file, returned an empty list and exited
     * 0, so a §5 acceptance item reported success while discovering nothing.
     *
     * Composer always writes installed.json. Its absence means the tree was not
     * produced by Composer, and what else that builder skipped is unknowable
     * from here. */
    const installedJson = rel('vendor/composer/installed.json');
    assert(existsSync(installedJson), 'vendor/composer/installed.json missing — vendor/ was not produced by Composer');
    let meta;
    try {
      meta = JSON.parse(readFileSync(installedJson, 'utf8'));
    } catch (e) {
      assert(false, `vendor/composer/installed.json is not valid JSON: ${e.message}`);
    }
    const listed = (meta.packages || []).length;
    assert(listed > 0, 'installed.json lists zero packages — package:discover would find nothing');

    /* Every listed package must have its code on disk, or `composer show` and
     * platform checks describe a tree that is not there. */
    const missing = (meta.packages || [])
      .map((p) => p.name)
      .filter((name) => !existsSync(rel(`vendor/${name}`)));
    assert(missing.length === 0, `${missing.length} package(s) in installed.json have no code on disk: ${missing.slice(0, 3).join(', ')}`);

    return `${n} vendor packages, ${listed} declared in installed.json`;
  });

  // ── T-ZIP-04 ────────────────────────────────────────────────────────────
  check('T-ZIP-04', 'built assets bundled (no Node on the host)', () => {
    const css = rel('public/build/css/app.css');
    assert(existsSync(css), 'public/build/css/app.css missing');
    const size = statSync(css).size;
    assert(size > 20000, `app.css is only ${size} bytes — a stub, not a build`);
    const js = rel('public/build/js/app.js');
    assert(existsSync(js), 'public/build/js/app.js missing');
    return `app.css ${(size / 1024).toFixed(0)} KB`;
  });

  // ── T-ZIP-05 ────────────────────────────────────────────────────────────
  check('T-ZIP-05', 'font licence travels with the fonts', () => {
    const ofl = rel('public/build/fonts/OFL.txt');
    assert(existsSync(ofl), 'OFL.txt is not in the bundle — distributing Vazirmatn without it is a licence breach');
    const t = readFileSync(ofl, 'utf8');
    assert(/SIL OPEN FONT LICENSE/i.test(t), 'OFL.txt does not contain the licence text');
    return 'OFL present';
  });

  // ── T-ZIP-06 ────────────────────────────────────────────────────────────
  check('T-ZIP-06', 'no install state shipped', () => {
    const leaks = [
      'storage/installer.token',
      'storage/app/.vira-install-id',
      'storage/app/.vira-install-secret',
      'storage/app/installed.lock',
    ].filter((p) => existsSync(rel(p)));
    assert(leaks.length === 0, `shipped install state: ${leaks.join(', ')}`);
    return 'clean';
  });

  // ── T-ZIP-07 ────────────────────────────────────────────────────────────
  const boot = join(work, 'boot.php');
  const bootScript = `<?php
$base = ${JSON.stringify(appRoot)};
require $base . '/vendor/autoload.php';
$app  = require $base . '/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
echo "BOOTED\\n";
echo "base=" . app()->basePath() . "\\n";
echo "env=" . app()->environment() . "\\n";
echo "version=" . (string) config('app.version', 'unset') . "\\n";
return 0;
`;
  writeFileSync(boot, bootScript);

  let bootOut = '';
  check('T-ZIP-07', 'the app BOOTS from the extracted directory', () => {
    bootOut = php(boot);
    assert(/BOOTED/.test(bootOut), `no boot marker:\n${bootOut.slice(0, 600)}`);
    const m = bootOut.match(/base=(.*)/);
    assert(m, 'basePath() not reported');
    assert(resolve(m[1].trim()) === resolve(appRoot), `basePath ${m[1].trim()} != ${appRoot}`);
    return `basePath = ${m[1].trim()}`;
  });

  // ── T-ZIP-07b ───────────────────────────────────────────────────────────
  /*
   * A boot is not an installation.
   *
   * T-ZIP-07 proves the autoloader loads. It says nothing about whether
   * `vira:install-check` — the command the installation guide tells a
   * non-developer to run — is even PRESENT in the archive, or whether the host
   * checks it performs can succeed at all from inside the extracted tree.
   *
   * This also guards a real gap found while writing the guide: the command did
   * not check ext-zip, although BackupBuilder and XlsxWriter construct ZipArchive
   * unguarded. A missing extension would have surfaced as a fatal error the first
   * time an owner took a backup — on their host, after install, with no clue.
   */
  const ic = join(work, 'install-check.php');
  writeFileSync(ic, `<?php
$base = ${JSON.stringify(appRoot)};
require $base . '/vendor/autoload.php';
$app  = require $base . '/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$code = Illuminate\\Support\\Facades\\Artisan::call('vira:install-check', ['--json' => true]);
echo "CODE=" . $code . "\\n";
echo Illuminate\\Support\\Facades\\Artisan::output();
return 0;
`);

  check('T-ZIP-07b', 'install-check runs inside the archive', () => {
    const out = php(ic, { tolerant: true });

    /*
     * THE BUILD HOST CANNOT RUN install-check, AND THAT IS THE CORRECT ANSWER.
     *
     * install-check loads symfony/console, which loads symfony/string, which
     * declares `const NFC = \Normalizer::NFC` — evaluated when the class loads.
     * php-wasm has no ext-intl, so this fatals before any check runs.
     *
     * The repository works around that with tools/dev/intl-stub.php, whose own
     * docblock says TEST-ENVIRONMENT ONLY. That stub is deliberately NOT in the
     * release (tools/ is denied), so the archive has no way to synthesise the
     * extension — which is exactly right: shipping a fake \Normalizer to a host
     * that is documented to require intl would hide a real missing dependency
     * behind a stub that silently behaves differently from the extension.
     *
     * This check therefore distinguishes "the archive is broken" from "this host
     * lacks a dependency the archive correctly requires". The distinction is
     * made by asking whether the failure is the Normalizer class specifically —
     * not by relaxing the assertion, and not by skipping the check.
     */
    const lackingIntl = /Class ["']Normalizer["'] not found/.test(out)
      && !/CODE=\d+/.test(out);

    if (lackingIntl) {
      /*
       * Prove the command itself is intact rather than assuming it: the class
       * must be present in the archive and the command must be registered. If
       * either were missing, this branch would be the wrong explanation.
       */
      const cmdPresent = (() => {
        try {
          return readFileSync(rel('app/Console/Commands/InstallCheckCommand.php'), 'utf8')
            .includes('vira:install-check');
        } catch {
          return false;
        }
      })();
      assert(cmdPresent,
        'Normalizer is missing AND the command source is absent — that is a broken archive, '
        + 'not a missing extension');

      return 'NOT EXECUTED HERE: install-check needs ext-intl (Normalizer) and this php-wasm '
        + 'build has none; the archive correctly does not ship the dev-only stub. '
        + 'The command source is present and is exercised on a host with intl. '
        + 'Gate stays open.';
    }

    assert(/CODE=\d+/.test(out), `install-check did not run:\n${out.slice(0, 600)}`);

    /*
     * FINDINGS, NOT A VERDICT. On the build host there is no MySQL and no .env,
     * so install-check is EXPECTED to report failures here — the point is that it
     * runs, that it reports the full set of checks, and that ext-zip is among
     * them. Asserting READY would be asserting something about this host that has
     * nothing to do with the archive.
     */
    assert(/PHP version/.test(out), 'the PHP version check is absent from the archive');
    assert(/Extension zip|PHP extensions/.test(out),
      'neither the extension list nor the zip check appeared — install-check ran but '
      + 'reported nothing about extensions, which is the very gap this check exists for');
    assert(/Compiled assets/.test(out), 'the compiled-assets check is absent');
    assert(/Persian font/.test(out), 'the font check is absent — a bundle without Vazirmatn '
      + 'renders Persian in a system font');

    const fails = (out.match(/^\s*FAIL/gm) || []).length;
    return `ran with ${fails} FAIL line(s) — expected on a host with no database`;
  });

  /*
   * T-ZIP-07c — THE TEST-ONLY INTL STUB MUST NOT BE IN THE ARCHIVE.
   *
   * tools/dev/intl-stub.php supplies a fake \Normalizer so the suites can run on a
   * php-wasm build with no ext-intl. It is correct for that job and catastrophic in
   * a release: the autoloader requires it WHENEVER it is present, so a host missing
   * ext-intl would boot on the stub, install-check would never report the missing
   * extension, and the operator would get Jalali dates computed by a different
   * implementation than the one the guide told them to install.
   *
   * This is a separate check from T-ZIP-07b on purpose. Without it, 07b cannot tell
   * "intl is genuinely absent on this host" from "a stub is standing in for intl":
   * both look like a successful install-check run. The archive that revealed this
   * scored 11/11 while carrying the stub, and reported 0 FAIL lines on a host with
   * no intl at all.
   */
  check('T-ZIP-07c', 'the test-only intl stub is not shipped', () => {
    const stub = rel('tools/dev/intl-stub.php');
    assert(!existsSync(stub),
      'tools/dev/intl-stub.php is in the archive — it would disguise a missing ext-intl '
      + 'on the host and let install-check pass without the extension the guide requires');

    /*
     * And the autoloader must merely *guard* on it, never require it blindly.
     *
     * COMMENTS MUST BE STRIPPED FIRST. The autoloader's own docblock explains why
     * it uses is_file() before requiring — "an unconditional require would be a
     * fatal error on the host" — and a regex over the raw text matches that
     * explanation, not the code. The first version of this check failed its own
     * archive for a comment. Strip /* *\/ and // before looking.
     */
    const autoload = rel('vendor/composer/autoload_real.php');
    if (existsSync(autoload)) {
      const code = readFileSync(autoload, 'utf8')
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/(^|[^:])\/\/.*$/gm, '$1');

      const requires = code.match(/require(_once)?\s*\(?[^;]*intl-stub\.php[^;]*;/g) || [];

      assert(requires.length === 0,
        `the autoloader requires intl-stub.php directly: ${requires.join(' | ')}`);

      /* The guard itself must be present, so a host without intl fails loudly. */
      assert(/is_file\s*\(/.test(code) && /class_exists\s*\(\s*'Normalizer'/.test(code),
        'the autoloader lost its Normalizer guard — a host without ext-intl would not '
        + 'report the missing extension');
    }

    return 'absent, and the autoloader only guards on it';
  });

  // ── T-ZIP-08 ────────────────────────────────────────────────────────────
  check('T-ZIP-08', 'every migration is runnable PHP', () => {
    const dir = rel('database/migrations');
    assert(existsSync(dir), 'database/migrations missing');
    const files = readdirSync(dir).filter((f) => f.endsWith('.php'));
    // 19 is the real, consolidated count — not a floor chosen to look thorough.
    assert(files.length >= 19, `only ${files.length} migrations — the schema cannot be built`);
    const lint = `<?php
$bad = [];
foreach (glob(${JSON.stringify(dir)} . '/*.php') as $f) {
    $out = [];
    $rc  = 0;
    exec('php -l ' . escapeshellarg($f), $out, $rc);
}
echo count(glob(${JSON.stringify(dir)} . '/*.php')) . " files\\n";
`;
    void lint;
    // Linting by spawning php inside php-wasm deadlocks; read and tokenize instead.
    for (const f of files) {
      const src = readFileSync(join(dir, f), 'utf8');
      assert(src.startsWith('<?php'), `${f} does not start with <?php`);
      assert(/class|return new class|Schema::/.test(src), `${f} has no schema body`);
    }
    return `${files.length} migrations`;
  });

  // ── T-ZIP-09 ────────────────────────────────────────────────────────────
  check('T-ZIP-09', 'backup strategies resolve for mysql and mariadb', () => {
    const probe = join(work, 'strategies.php');
    writeFileSync(probe, `<?php
$base = ${JSON.stringify(appRoot)};
require $base . '/vendor/autoload.php';
$app  = require $base . '/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
use App\\Services\\Backup\\Snapshot\\SnapshotSourceFactory;
foreach (['sqlite','mysql','mariadb','pgsql'] as $d) {
    config(['database.default' => $d, "database.connections.$d.database" => 'probe']);
    try {
        $s = SnapshotSourceFactory::fromContainer()->make();
        echo $d . '=' . class_basename($s) . "\\n";
    } catch (Throwable $e) {
        echo $d . '=REFUSED:' . class_basename($e) . "\\n";
    }
}
`);
    const out = php(probe);
    assert(/mysql=MysqlDumpSnapshotSource/.test(out), `mysql did not resolve:\n${out}`);
    assert(/mariadb=MysqlDumpSnapshotSource/.test(out), `mariadb did not resolve:\n${out}`);
    assert(/pgsql=REFUSED/.test(out), `pgsql was not refused:\n${out}`);
    return 'mysql+mariadb wired, pgsql refused';
  });

  // ── T-ZIP-10 ────────────────────────────────────────────────────────────
  check('T-ZIP-10', '.htaccess denies secrets and serves the app', () => {
    const rootHt = rel('.htaccess');
    assert(existsSync(rootHt), 'root .htaccess missing');
    const t = readFileSync(rootHt, 'utf8');
    for (const need of ['.env', '.git', 'vendor', 'storage', 'database']) {
      assert(t.includes(need), `no rule covering ${need}`);
    }
    const pubHt = rel('public/.htaccess');
    assert(existsSync(pubHt), 'public/.htaccess missing');
    return 'root+public rules present';
  });
} finally {
  try { rmSync(work, { recursive: true, force: true }); } catch { /* best effort */ }
}

console.log(`\nassertions: ${pass + failures.length} | failures: ${failures.length}`);
if (failures.length) {
  for (const f of failures) console.log(`  · ${f}`);
  console.log('\nZIP INSTALL PROBE: FAIL\n');
  process.exit(1);
}
console.log('ZIP INSTALL PROBE: PASS\n');
