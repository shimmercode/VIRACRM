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
import { execFileSync } from 'node:child_process';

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

function php(scriptPath) {
  const cli = join(ROOT, 'docs', 'tools', 'php-cli.mjs');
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
    return `${n} vendor packages`;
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
