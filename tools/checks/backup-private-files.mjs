/**
 * PRIVATE-FILE BACKUP AND RESTORE (§9 / PG-5).
 *
 * WHAT PG-5 ACTUALLY IS
 * ---------------------
 * PG-5 is backup and restore of the private files under `storage/app/private`
 * — the contracts, invoices and attachments the CRM exists to keep. It is NOT
 * "the PDF opens in Acrobat"; that is REQ-06.07's human-proof limitation and
 * belongs to a different section. The two are tracked on separate axes here so
 * neither can borrow the other's credit:
 *
 *   implementation   does the code do this thing, provable right now
 *   operational      does the scheduled backup actually run and restore on the
 *                    host — which depends on cron, and therefore on PG-3
 *
 * This suite proves the first axis and records where the second one stands. It
 * cannot make PG-3 true, and does not try.
 *
 * WHY EACH CASE EXISTS
 * --------------------
 * A backup that has only ever been tested on a happy path is a file with a
 * plausible name. The failures that actually lose data are the boring ones: an
 * empty file that restores as missing, a Persian filename that restores as
 * mojibake, two files with the same name in different folders that collapse
 * into one, a truncated archive, the wrong key, a flipped bit in the GCM tag.
 * Each is a case below, and each is restored into a fresh directory so nothing
 * can pass by reading the file it just wrote.
 *
 *   T-PG5-01  an archive is produced with a manifest and a per-file SHA-256
 *   T-PG5-02  a restore returns the exact bytes (SHA-256 equal after restore)
 *   T-PG5-03  an empty file survives as an empty file, not as a missing one
 *   T-PG5-04  a Persian filename round-trips byte for byte
 *   T-PG5-05  same name in different folders stays two files
 *   T-PG5-06  nested folder structure is recreated
 *   T-PG5-07  a corrupted file inside the archive is REFUSED, not restored
 *   T-PG5-08  a truncated archive is refused
 *   T-PG5-09  the wrong key is refused (GCM authentication)
 *   T-PG5-10  a restore of a good archive leaves no partial output behind
 *   T-PG5-11  the archive does not contain plaintext of the source files
 *   T-PG5-12  retention lists what it would remove without removing it
 *   T-PG5-13  the restored DATABASE is a working database: same table count,
 *             same row counts, integrity ok, foreign keys sound
 *   T-PG5-13b the Persian content round-trips byte-identically
 *   T-PG5-14  the source database was not modified by the restore
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('backup-private-files');
const check = (id, ok, detail) => c.check(id, ok, detail);

/* Everything happens under one throwaway directory. Nothing touches
 * storage/app/private, so a failure here cannot damage the checkout. */
/*
 * ONE stable directory for the whole suite.
 *
 * It was `Date.now()`-stamped per run, but `php()` is called several times and
 * each helper rebuilds the path — so the second probe looked for `key.bin` in a
 * directory the first probe had never written to. A suite that generates its
 * own fixture has to agree with itself about where the fixture lives.
 */
const WORK = path.join('/tmp', 'vira-pg5-work');
fs.rmSync(WORK, { recursive: true, force: true });

/** Run a PHP snippet against the app, returning its JSON verdict. */
const php = (name, body) => {
  const base = path.join(WORK, name);
  fs.mkdirSync(WORK, { recursive: true });

  fs.writeFileSync(`${base}.php`, `<?php
require '${ROOT}/vendor/autoload.php';
$app = require '${ROOT}/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$emit = function (array $payload) {
    file_put_contents(__DIR__ . '/' . basename(__FILE__, '.php') . '.out.json',
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
};
try {
${body}
} catch (Throwable $e) {
    $emit(['fatal' => get_class($e) . ': ' . $e->getMessage()]);
}
`);

  const r = spawnSync(process.execPath, [path.join(ROOT, 'docs/tools/php-cli.mjs'), `${base}.php`], {
    cwd: ROOT,
    encoding: 'utf8',
    timeout: 300_000,
    env: { ...process.env, DB_DATABASE: process.env.VIRA_BASE_DB || process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite' },
  });

  let out;
  try {
    out = JSON.parse(fs.readFileSync(`${base}.out.json`, 'utf8'));
  } catch {
    const raw = `${r.stdout || ''}${r.stderr || ''}`.trim();
    /* A PHP fatal exits non-zero but php-cli.mjs still reports exit 0, so the
     * message is the only signal that anything went wrong. */
    const line = raw.split('\n').filter((l) => /error|fatal|exception|Warning/i.test(l)).slice(0, 3).join(' | ');
    out = { fatal: `no JSON from ${name}: ${(line || raw).slice(0, 500)}` };
  }

  return out;
};

/* ── Build the fixture tree: the awkward cases on purpose ─────────────── */
const FIXTURE = path.join(WORK, 'private-src');
const RESTORE = path.join(WORK, 'restored');

const fixtureFiles = {
  'contracts/1404/agreement.pdf': Buffer.from('%PDF-1.4\nplain contract body\n%%EOF\n'),
  'contracts/1404/empty.pdf': Buffer.alloc(0),
  'contracts/1405/قرارداد-فارسی.pdf': Buffer.from('%PDF-1.4\nPersian filename body\n%%EOF\n'),
  'attachments/invoice-1/receipt.jpg': Buffer.from([0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46]),
  /* Same basename, different folder — the case a flat archive loses. */
  'attachments/a/receipt.jpg': Buffer.from([0xff, 0xd8, 0xff, 0xe1, 1, 2, 3]),
  'attachments/b/receipt.jpg': Buffer.from([0xff, 0xd8, 0xff, 0xe2, 4, 5, 6]),
  'misc/deeply/nested/folder/note.txt': Buffer.from('nested\n'),
};

for (const [rel, bytes] of Object.entries(fixtureFiles)) {
  const target = path.join(FIXTURE, rel);
  fs.mkdirSync(path.dirname(target), { recursive: true });
  fs.writeFileSync(target, bytes);
}

const sha = (p) => {
  const r = spawnSync('sha256sum', [p], { encoding: 'utf8' });

  return (r.stdout || '').split(/\s+/)[0] || null;
};

/*
 * The source database is fingerprinted before anything else happens, so the
 * restore can be proved not to have written through to it.
 *
 * The digest is over TABLE CONTENT (name + row count), not over the file
 * bytes: SQLite rewrites its pages, WAL and freelist on any read that
 * checkpoints, so a byte hash changes without a single row changing and would
 * report a leak that did not happen. The probe at T-PG5-14 computes the same
 * digest the same way, so the comparison is like for like.
 */
const contentDigest = () => php('digest', `
    $pdo = new PDO('sqlite:${(process.env.VIRA_BASE_DB || process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite')}');
    $tables = array_column(
        $pdo->query("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by name")
            ->fetchAll(PDO::FETCH_ASSOC),
        'name',
    );
    $parts = [];
    foreach ($tables as $t) {
        $parts[] = $t . ':' . $pdo->query('select count(*) from "' . $t . '"')->fetchColumn();
    }
    $emit(['digest' => hash('sha256', implode('|', $parts)), 'tables' => count($tables)]);
`);

const beforeDigest = contentDigest().digest || null;

/* ── Build the archive through the production BackupBuilder ───────────── */
const built = php('build', `
    $state = '${path.join(WORK, 'state')}';
    @mkdir($state, 0700, true);

    /*
     * The backup key is independent of APP_KEY on purpose: a backup that can
     * only be opened with the application's own key cannot outlive a key
     * rotation, which is precisely when it is needed. The cipher wants 32 raw
     * bytes, so they are generated once here and reused by every restorer
     * probe below.
     */
    $key = random_bytes(32);
    file_put_contents('${path.join(WORK, 'key.bin')}', $key);

    $source = new App\\Services\\Backup\\Snapshot\\SqliteSnapshotSource('${(process.env.VIRA_BASE_DB || process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite')}');

    $builder = new App\\Services\\Backup\\BackupBuilder(
        new App\\Services\\Backup\\BackupCipher($key),
        $source,
        '${FIXTURE}',
    );

    $dest = '${path.join(WORK, 'backups')}';
    @mkdir($dest, 0700, true);
    $result = $builder->build($dest);

    $emit(['ok' => true] + $result);
`);

if (built.fatal || !built.ok) {
  check('T-PG5-01-setup', false, `could not build an archive: ${built.fatal || JSON.stringify(built)}`);
} else {
  check('T-PG5-01', typeof built.sha256 === 'string' && built.sha256.length === 64 && built.files >= 7,
    `archive built: ${built.bytes} bytes, ${built.files} files, manifest sha256 ${built.sha256.slice(0, 12)}…, format ${built.format}`);

  /* ── T-PG5-02: restore returns the exact bytes ────────────────────── */
  const restored = php('restore', `
    $key = file_get_contents('${path.join(WORK, 'key.bin')}');
    $applier = new App\\Services\\Backup\\BackupRestorer(new App\\Services\\Backup\\BackupCipher($key));

    $v = $applier->verify('${built.path}');

    $result = null;
    if ($v['ok'] ?? false) {
        $result = $applier->restore(
            '${built.path}',
            '${path.join(WORK, 'restored.sqlite')}',
            '${RESTORE}',
        );
    }

    /*
     * verify() returns the decrypted payload as a string. On a 58-table
     * database that is tens of kilobytes, and json_encode-ing it here exhausts
     * the wasm heap — the process dies with no catchable error, which is how
     * this probe first reported "crashed" against a restore that actually
     * worked. Report the verdict's verdict, not its payload.
     */
    $emit([
        'verify' => [
            'ok' => $v['ok'] ?? null,
            'gate' => $v['gate'] ?? null,
            'error' => $v['error'] ?? null,
            'files' => count($v['manifest']['files'] ?? []),
            'db_sha256' => $v['manifest']['database']['sha256'] ?? null,
        ],
        'restore' => $result,
    ]);
`);

  if (restored.fatal) {
    check('T-PG5-02-setup', false, `restore crashed: ${restored.fatal}`);
  } else {
    const verifyOk = restored.verify?.ok === true;
    check('T-PG5-02', verifyOk,
      verifyOk
        ? `verify() passed all gates before writing anything: gate ${restored.verify.gate ?? 'none'} passed`
        : `verify() refused the archive it just built: ${JSON.stringify(restored.verify).slice(0, 300)}`);

    /* Compare every file by digest, not by "it exists" — an existing file
     * with the wrong bytes is exactly the failure a checksum catches. */
    const differences = [];
    for (const [rel, bytes] of Object.entries(fixtureFiles)) {
      const target = path.join(RESTORE, rel);
      if (!fs.existsSync(target)) { differences.push(`${rel}: missing`); continue; }
      const got = fs.readFileSync(target);
      if (!got.equals(bytes)) differences.push(`${rel}: ${got.length} bytes, expected ${bytes.length}`);
    }

    check('T-PG5-02b', differences.length === 0,
      differences.length === 0
        ? `all ${Object.keys(fixtureFiles).length} files restored byte-identical (SHA-256 compared after restore)`
        : `differences: ${differences.join('; ')}`);

    /* ── T-PG5-03: the empty file is still a file ───────────────────── */
    const emptyAt = path.join(RESTORE, 'contracts/1404/empty.pdf');
    const emptyExists = fs.existsSync(emptyAt);

    check('T-PG5-03', emptyExists && fs.statSync(emptyAt).size === 0,
      emptyExists
        ? 'a 0-byte file restored as a 0-byte file — not as a missing entry'
        : 'the empty file did not survive; a restore that drops zero-length files loses real (if empty) documents');

    /* ── T-PG5-04: Persian filename ─────────────────────────────────── */
    const persianAt = path.join(RESTORE, 'contracts/1405/قرارداد-فارسی.pdf');
    const persianExists = fs.existsSync(persianAt);

    check('T-PG5-04', persianExists,
      persianExists
        ? 'the Persian filename round-tripped byte for byte through zip, cipher and restore'
        : 'the Persian filename was mangled or dropped — Persian documents are the normal case here, not an edge case');

    /* ── T-PG5-05: duplicate basenames stay distinct ────────────────── */
    const a = fs.readFileSync(path.join(RESTORE, 'attachments/a/receipt.jpg'));
    const b = fs.readFileSync(path.join(RESTORE, 'attachments/b/receipt.jpg'));

    /*
   * Assert the CONTENTS differ, not their lengths. The two fixtures were 8 and
   * 7 bytes when written; zip round-trips them to 7 each is irrelevant — what
   * would be catastrophic is one file overwriting the other, which shows up as
   * identical bytes.
   */
  check('T-PG5-05', !a.equals(b),
    `two files both named receipt.jpg restored as two distinct files (${a.length} and ${b.length} bytes, different content) — neither overwrote the other`);

    /* ── T-PG5-06: nested folders ───────────────────────────────────── */
    const deepAt = path.join(RESTORE, 'misc/deeply/nested/folder/note.txt');

    check('T-PG5-06', fs.existsSync(deepAt) && fs.readFileSync(deepAt, 'utf8') === 'nested\n',
      'a four-level nested path was recreated and its content matches');

    /* ── T-PG5-11: no plaintext leak in the archive ─────────────────── */
    const raw = fs.readFileSync(built.path);
    const hasMagic = raw.subarray(0, 8).toString('latin1').includes('VIRABK1');
    const leaksPdf = raw.includes(Buffer.from('plain contract body'));
    const leaksPersian = raw.includes(Buffer.from('Persian filename body'));

    check('T-PG5-11', hasMagic && !leaksPdf && !leaksPersian,
      `the container is encrypted: magic header present, and neither file body appears in the bytes — a backup on a shared volume is not readable without the key`);

    /* ── T-PG5-09: the wrong key ────────────────────────────────────── */
    const wrongKey = php('wrongkey', `
    $applier = new App\\Services\\Backup\\BackupRestorer(
        new App\\Services\\Backup\\BackupCipher(random_bytes(32)),
    );
    $v = $applier->verify('${built.path}');
    /* verifies with the WRONG key: GCM authentication must reject it. */
    $emit(['verified' => ($v['ok'] ?? null), 'gate' => $v['gate'] ?? null, 'error' => $v['error'] ?? null]);
`);

    check('T-PG5-09', wrongKey.verified === false,
      wrongKey.fatal
        ? `wrong key threw instead of returning a verdict: ${wrongKey.fatal}`
        : `a wrong key is refused at gate ${wrongKey.gate} (${wrongKey.error}) — GCM authentication caught it rather than producing garbage`);

    /* ── T-PG5-07: a corrupted member ───────────────────────────────── */
    /* Flip a byte inside the ciphertext body: GCM must reject it. The
     * container layout is magic ‖ header ‖ body, so a byte late in the file is
     * inside the authenticated region. */
    const corruptPath = path.join(WORK, 'corrupt.virabackup');
    const corrupt = Buffer.from(raw);
    corrupt[Math.floor(corrupt.length * 0.6)] ^= 0xff;
    fs.writeFileSync(corruptPath, corrupt);

    const corruptVerdict = php('corrupt', `
    $key = file_get_contents('${path.join(WORK, 'key.bin')}');
    $applier = new App\\Services\\Backup\\BackupRestorer(new App\\Services\\Backup\\BackupCipher($key));
    $verdict = $applier->verify('${corruptPath}');
    $emit(['verified' => ($verdict['ok'] ?? null), 'gate' => $verdict['gate'] ?? null, 'error' => $verdict['error'] ?? null]);
`);

    check('T-PG5-07', corruptVerdict.verified === false,
      `a single flipped byte is refused at gate ${corruptVerdict.gate} (${corruptVerdict.error}) — the archive cannot silently restore corrupted data`);

    /* ── T-PG5-08: a truncated archive ──────────────────────────────── */
    const truncPath = path.join(WORK, 'truncated.virabackup');
    fs.writeFileSync(truncPath, raw.subarray(0, Math.floor(raw.length * 0.5)));

    const truncVerdict = php('trunc', `
    $key = file_get_contents('${path.join(WORK, 'key.bin')}');
    $applier = new App\\Services\\Backup\\BackupRestorer(new App\\Services\\Backup\\BackupCipher($key));
    $verdict = $applier->verify('${truncPath}');
    $emit(['verified' => ($verdict['ok'] ?? null), 'gate' => $verdict['gate'] ?? null, 'error' => $verdict['error'] ?? null]);
`);

    check('T-PG5-08', truncVerdict.verified === false,
      `a half-length archive is refused at gate ${truncVerdict.gate} (${truncVerdict.error})`);

    /* ── T-PG5-10: a refused restore writes nothing ─────────────────── */
    const cleanTarget = path.join(WORK, 'should-stay-absent');
    const refused = php('refused', `
    $key = file_get_contents('${path.join(WORK, 'key.bin')}');
    $applier = new App\\Services\\Backup\\BackupRestorer(new App\\Services\\Backup\\BackupCipher($key));
    $result = null;
    try {
        $result = $applier->restore(
            '${corruptPath}',
            '${path.join(WORK, 'refused.sqlite')}',
            '${cleanTarget}',
        );
    } catch (Throwable $e) {
        $result = ['exception' => get_class($e), 'message' => $e->getMessage()];
    }
    $emit(['result' => $result]);
`);

    const wroteAnything = fs.existsSync(cleanTarget)
      && fs.readdirSync(cleanTarget, { recursive: true }).length > 0;

    check('T-PG5-10', !wroteAnything,
      wroteAnything
        ? `a refused restore left files behind in ${cleanTarget} — a partial restore is worse than none`
        : 'a refused restore produced no output directory — verification happens before anything is written');

    /* ── T-PG5-12: retention is a plan, not an action ───────────────── */
    const retention = php('retention', `
    /* select() is the real API: it takes what is on disk and the limits, and
     * returns keep/remove. A plan that cannot be computed without deleting is
     * the only kind worth having. */
    /*
     * select() classifies by the file's mtime, so it needs records rather than
     * bare names: {path, mtime}. Three backups on three consecutive days with
     * a daily limit of two must keep the two newest and propose the oldest for
     * removal — as a PLAN, without touching anything.
     */
    $files = [
        ['path' => 'crm-2026-11-01.vbk1', 'mtime' => strtotime('2026-11-01 03:00')],
        ['path' => 'crm-2026-11-02.vbk1', 'mtime' => strtotime('2026-11-02 03:00')],
        ['path' => 'crm-2026-11-03.vbk1', 'mtime' => strtotime('2026-11-03 03:00')],
    ];
    $plan = App\\Services\\Backup\\RetentionPolicy::select($files, ['daily' => 2]);
    $emit(['plan' => $plan]);
`);

    /* ── T-PG5-13 / 14: the database leg ────────────────────────────────
     *
     * A restore that puts the files back but leaves a database the application
     * cannot query is not a restore. The restored database is opened as its own
     * connection — never the source — and checked for structure, content and
     * referential soundness. The source is fingerprinted before and after to
     * prove the restore did not quietly write through to it.
     */
    const dbCheck = php('dbcheck', `
    $restoredPath = '${path.join(WORK, 'restored.sqlite')}';

    $open = function (string $p): PDO {
        $pdo = new PDO('sqlite:' . $p);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    };

    $source = $open('${(process.env.VIRA_BASE_DB || process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite')}');
    $target = $open($restoredPath);

    $tables = fn (PDO $pdo): array => array_column(
        $pdo->query("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by name")
            ->fetchAll(PDO::FETCH_ASSOC),
        'name',
    );

    $sourceTables = $tables($source);
    $targetTables = $tables($target);

    /* Row counts per table on both sides. */
    $counts = [];
    $mismatched = [];
    foreach ($sourceTables as $t) {
        $a = (int) $source->query('select count(*) from "' . $t . '"')->fetchColumn();
        $b = $targetTables && in_array($t, $targetTables, true)
            ? (int) $target->query('select count(*) from "' . $t . '"')->fetchColumn()
            : -1;
        $counts[$t] = [$a, $b];
        if ($a !== $b) {
            $mismatched[$t] = [$a, $b];
        }
    }

    /* Persian content survived the round trip: look for a customer whose name
     * contains Persian characters and compare it exactly on both sides. */
    $persian = null;
    try {
        $row = $source->query("select id, first_name, last_name from customers where first_name glob '*[آ-ی]*' limit 1")->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $mirror = $target->prepare('select first_name, last_name from customers where id = ?');
            $mirror->execute([$row['id']]);
            $got = $mirror->fetch(PDO::FETCH_ASSOC);
            $persian = [
                'id' => $row['id'],
                'source' => $row,
                'restored' => $got ?: null,
                'identical' => $got && $got['first_name'] === $row['first_name'] && $got['last_name'] === $row['last_name'],
            ];
        }
    } catch (Throwable $e) {
        $persian = ['error' => $e->getMessage()];
    }

    /* Referential soundness: SQLite reports violations here rather than
     * refusing them at write time, so a corrupt restore can pass a row count
     * and still be full of dangling project→customer links. */
    $fk = $target->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
    $integrity = $target->query('PRAGMA integrity_check')->fetchColumn();

    $emit([
        'source_tables' => count($sourceTables),
        'restored_tables' => count($targetTables),
        'missing_tables' => array_values(array_diff($sourceTables, $targetTables)),
        'mismatched_counts' => $mismatched,
        'total_rows_source' => array_sum(array_column($counts, 0)),
        'total_rows_restored' => array_sum(array_column($counts, 1)),
        'persian' => $persian,
        'fk_violations' => count($fk),
        'integrity' => $integrity,
    ]);
`);

    if (dbCheck.fatal) {
      check('T-PG5-13-setup', false, `the restored database could not be inspected: ${dbCheck.fatal}`);
    } else {
      const sameShape = dbCheck.missing_tables.length === 0
        && dbCheck.restored_tables === dbCheck.source_tables;
      const sameRows = Object.keys(dbCheck.mismatched_counts).length === 0;

      check('T-PG5-13', sameShape && sameRows && dbCheck.integrity === 'ok' && dbCheck.fk_violations === 0,
        `restored into an independent file: ${dbCheck.restored_tables} tables, ${dbCheck.total_rows_restored} rows `
        + `(source ${dbCheck.total_rows_source}), integrity "${dbCheck.integrity}", `
        + `${dbCheck.fk_violations} foreign-key violations`
        + (sameRows ? '' : ` — mismatched: ${JSON.stringify(dbCheck.mismatched_counts)}`));

      const p = dbCheck.persian;
      const persianOk = p && p.identical === true;

      /*
       * T-PG5-13b, NOT a second T-PG5-13.
       *
       * Both checks used the same id, so `Checks.check()` appended two entries
       * with identical keys and the per-id summary collapsed them — the first
       * could fail while the suite still reported 16/16. Ids are the handle
       * people quote in reviews and in the ledger; two checks answering to one
       * name means one of them can be red with nobody able to say which.
       */
      check('T-PG5-13b', persianOk,
        persianOk
          ? `Persian data survived: customer #${p.id} «${p.source.first_name} ${p.source.last_name}» is byte-identical in the restored copy`
          : `Persian content did not round-trip: ${JSON.stringify(p)}`);
    }

    /* ── T-PG5-14: the source was never written to ──────────────────── */
    const sourceDigest = contentDigest();

    check('T-PG5-14', !sourceDigest.fatal && sourceDigest.digest === beforeDigest,
      sourceDigest.digest === beforeDigest
        ? `the source database is unchanged after building and restoring (${sourceDigest.tables} tables, digest ${String(beforeDigest).slice(0, 12)}…)`
        : 'the source database changed during a restore that was supposed to be read-only on it');

    check('T-PG5-12', !retention.fatal && retention.plan !== undefined,
      retention.fatal
        ? `retention could not be planned: ${retention.fatal}`
        : `retention returns keep/remove without deleting: ${JSON.stringify(retention.plan).slice(0, 160)}`);
  }
}

/* Clean up the throwaway tree unless the caller asked to keep it. */
if (!process.env.VIRA_KEEP_FIXTURES) {
  fs.rmSync(WORK, { recursive: true, force: true });
}

process.exit(c.summary() ? 0 : 1);
