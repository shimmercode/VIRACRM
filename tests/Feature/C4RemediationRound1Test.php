<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\LedgerIntegrityError;
use App\Support\Migrations\MigrationAudit;
use App\Support\Migrations\MigrationGrantLedger;
use Tests\ViraTestCase;

/**
 * REGRESSION TESTS FOR THE ROUND-1 SECURITY REMEDIATION.
 *
 * One method per finding in `docs/C4_POST_FIX_VERIFICATION.md`, and each one
 * reproduces the ATTACK the finding described — not a proxy for it. A test that
 * only asserts "the method throws" would pass against the broken build too, for
 * the wrong reason, so each case here builds the forged state first and asserts
 * the specific refusal.
 *
 * BEFORE / AFTER, MEASURED
 * ------------------------
 *   R1  v2 record downgraded to v1, anchor matched        before: ACCEPTED  → now: refused
 *   R2  v1 record injected after a v2 record              before: ACCEPTED  → now: refused
 *   R3  anchor deleted, then repaired                     before: repaired  → now: refused
 *   R4  anchor written into a world-writable directory    before: ACCEPTED  → now: refused
 *   R5  ledger read at 0666                               before: ACCEPTED  → now: refused
 *   R6  anchor read at 0666                               before: ACCEPTED  → now: refused
 *   R7  symlinked ledger                                  before: ACCEPTED  → now: refused
 *   R8  symlinked anchor                                  before: ACCEPTED  → now: refused
 *   R9  file created at the instant of `fopen`            before: 0666      → now: 0600
 *   R10 genuine legacy v1 chain                           before: ACCEPTED  → now: ACCEPTED (must not regress)
 *   R11 audit mirror in a console/test context            before: writes    → now: does not
 *
 * WHAT IS NOT COVERED HERE, AND WHY
 * ---------------------------------
 *   - ownership (`chown`/`fileowner`) cannot be exercised: there is no POSIX
 *     identity API under php-wasm and the tests run as a single uid. Recorded as
 *     BLOCKED, not as PASS. See OD-C4-08.
 *   - the `is_link` → `fopen` race cannot be closed from PHP (no `O_NOFOLLOW`).
 *     Covered by the directory mode instead; documented, not claimed.
 *   - Recovery concurrency (R13/R14) needs two OS processes and lives in
 *     `tests/Concurrency/run.mjs`.
 */
final class C4RemediationRound1Test extends ViraTestCase
{
    private string $dir = '';

    public function run(): void
    {

        /*
         * BOOT THE APPLICATION BEFORE TOUCHING THE GRANT LEDGER.
         *
         * MigrationGrantLedger derives its HMAC subkey from config('app.key') and
         * refuses to issue a grant when there is no key — by design, and correctly:
         * an unsigned grant is forgeable evidence. But this class used to run with no
         * container at all, so the Config facade threw, the ledger read that as "no
         * key", and every test here failed on APP_KEY before it could measure the
         * tamper behaviour it exists to measure. The failure looked like a product
         * regression when it was a missing boot.
         */
        \Tests\support\DatabaseHarness::bootApplication('r1');

        $this->dir = sys_get_temp_dir() . '/c4-r1-' . bin2hex(random_bytes(6));
        @mkdir($this->dir, 0700, true);

        try {
            $this->r1DowngradeToV1();
            $this->r2InjectedV1AfterV2();
            $this->r3AnchorDeleted();
            $this->r4AnchorDirectory();
            $this->r5LedgerReadPermissions();
            $this->r6AnchorReadPermissions();
            $this->r7SymlinkedLedger();
            $this->r8SymlinkedAnchor();
            $this->r9CreationWindow();
            $this->r10LegacyV1StillWorks();
            $this->r11AuditMirrorIsolation();
            $this->r12MarkerIsRequiredForV2();
        } finally {
            $this->removeTree($this->dir);
        }
    }

    /* ══ R1 — v2 → v1 downgrade ═══════════════════════════════════════════ */

    private function r1DowngradeToV1(): void
    {
        $this->fresh('r1');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-r1');

        $record = json_decode($this->read($this->ledger()), true);
        $this->assertSame(2, (int) $record['v'], 'R1 the record was written as v2');

        /* THE ATTACK: strip the MAC, write a plain hash, keep the anchor consistent. */
        unset($record['v'], $record['hmac']);
        $record['hash'] = hash('sha256', $this->canonical($record));

        $this->write($this->ledger(), json_encode($record, JSON_UNESCAPED_SLASHES) . "\n");

        /* Attack variant A: the anchor loses `sig` too. */
        $this->write($this->anchor(), json_encode([
            'count' => 1,
            'head' => $record['hash'],
            'ts' => '2026-12-05T00:00:00+00:00',
        ]));

        $this->assertFalse(
            MigrationGrantLedger::integrityCheckPasses(),
            'R1 a v2 record downgraded to v1 must not verify, even with a matching anchor'
        );

        $this->assertThrows(
            LedgerIntegrityError::class,
            fn () => MigrationGrantLedger::entries(),
            'R1 and reading it raises an integrity error, not a policy one'
        );

        /* Attack variant B: the attacker leaves `sig: 2` in place. */
        $this->write($this->anchor(), json_encode([
            'count' => 1,
            'head' => $record['hash'],
            'ts' => '2026-12-05T00:00:00+00:00',
            'sig' => 2,
        ]));

        $this->assertFalse(
            MigrationGrantLedger::integrityCheckPasses(),
            'R1 with the anchor still claiming sig=2 the downgrade is refused'
        );
    }

    /* ══ R2 — a v1 record injected after a v2 record ═════════════════════ */

    private function r2InjectedV1AfterV2(): void
    {
        $this->fresh('r2');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-a');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-b');

        $rows = $this->lines($this->ledger());
        $last = json_decode($rows[1], true);

        /* THE ATTACK: append a record with no MAC, chained to the real head. */
        $forged = [
            'seq' => 3,
            'key' => 'token:up:INJECTED',
            'token' => 'token',
            'direction' => 'up',
            'nonce' => 'INJECTED',
            'event' => 'grant_consumed',
            'pid' => 1,
            'ts' => '2026-12-05T00:00:00+00:00',
            'prev' => $last['hmac'],
        ];
        $forged['hash'] = hash('sha256', $this->canonical($forged));

        $this->write($this->ledger(), implode("\n", $rows) . "\n"
            . json_encode($forged, JSON_UNESCAPED_SLASHES) . "\n");

        $this->write($this->anchor(), json_encode([
            'count' => 3,
            'head' => $forged['hash'],
            'ts' => '2026-12-05T00:00:00+00:00',
            'sig' => 2,
        ]));

        $this->assertFalse(
            MigrationGrantLedger::integrityCheckPasses(),
            'R2 a v1 record appended after v2 must not verify'
        );
    }

    /* ══ R3 — a deleted anchor is not a repairable state ═════════════════ */

    private function r3AnchorDeleted(): void
    {
        $this->fresh('r3');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-1');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-2');

        @unlink($this->anchor());

        $diagnosis = MigrationGrantLedger::diagnose();

        /* F3 gave the states explicit, upper-case names and a per-state exit code,
         * because the command has to hand the shell a distinguishable status rather
         * than a generic 1. The ASSERTION is the same one: a missing anchor is its
         * own state and must not be folded into a count mismatch. */
        $this->assertSame(
            'ANCHOR_MISSING',
            $diagnosis['state'],
            'R3 a missing anchor is diagnosed as its own state, not as ledger-ahead'
        );

        $this->assertSame(
            3,
            $diagnosis['exit'],
            'R3 the missing-anchor state carries its own exit code'
        );

        $this->assertThrows(
            LedgerIntegrityError::class,
            fn () => MigrationGrantLedger::repairAnchorFromVerifiedLedger(),
            'R3 repair refuses to rebuild a deleted witness from the ledger'
        );

        $this->assertFalse(
            MigrationGrantLedger::integrityCheckPasses(),
            'R3 reading refuses while the witness is gone'
        );

        /* And the file is still absent — the refusal did not quietly recreate it. */
        clearstatcache(true, $this->anchor());
        $this->assertFalse(is_file($this->anchor()), 'R3 the anchor was not recreated');
    }

    /* ══ R4 — the anchor directory ═══════════════════════════════════════ */

    private function r4AnchorDirectory(): void
    {
        $ledgerDir = $this->dir . '/r4-ledger';
        $anchorDir = $this->dir . '/r4-anchor';
        @mkdir($ledgerDir, 0700, true);
        @mkdir($anchorDir, 0700, true);
        chmod($anchorDir, 0777);

        MigrationGrantLedger::usePath($ledgerDir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($anchorDir . '/anchor.json');

        clearstatcache(true, $anchorDir);
        $this->assertSame('0777', sprintf('%04o', fileperms($anchorDir) & 07777), 'R4 the directory really is 0777');

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGrantLedger::consumeOnce('token', 'up', 'nonce'),
            'R4 an anchor may not be written into a world-writable directory'
        );

        /* The refusal came before the write: no anchor file was created. */
        clearstatcache(true, $anchorDir . '/anchor.json');
        $this->assertFalse(
            is_file($anchorDir . '/anchor.json'),
            'R4 nothing was written into the unsafe directory'
        );
    }

    /* ══ R5 — reading a ledger that others can reach ═════════════════════ */

    private function r5LedgerReadPermissions(): void
    {
        $this->fresh('r5');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce');

        chmod($this->ledger(), 0666);

        $this->assertThrows(
            LedgerIntegrityError::class,
            fn () => MigrationGrantLedger::entries(),
            'R5 a ledger readable by other accounts is not read silently'
        );

        chmod($this->ledger(), 0644);
        $this->assertThrows(
            LedgerIntegrityError::class,
            fn () => MigrationGrantLedger::entries(),
            'R5 group/other READ is enough to refuse as well'
        );
    }

    /* ══ R6 — reading an anchor that others can reach ════════════════════ */

    private function r6AnchorReadPermissions(): void
    {
        $this->fresh('r6');
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce');

        chmod($this->anchor(), 0666);

        $this->assertThrows(
            LedgerIntegrityError::class,
            fn () => MigrationGrantLedger::entries(),
            'R6 an anchor writable by other accounts is not read silently'
        );
    }

    /* ══ R7 — a symlinked ledger ════════════════════════════════════════ */

    private function r7SymlinkedLedger(): void
    {
        $this->fresh('r7');

        $target = $this->dir . '/r7-target.txt';
        file_put_contents($target, "ORIGINAL\n");
        chmod($target, 0644);

        @unlink($this->ledger());
        symlink($target, $this->ledger());

        $this->assertTrue(is_link($this->ledger()), 'R7 the fixture really is a symlink');

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGrantLedger::consumeOnce('token', 'up', 'nonce'),
            'R7 appending through a symlinked ledger is refused'
        );

        /* And the target was not chmod'd or appended to. */
        clearstatcache(true, $target);
        $this->assertSame('0644', sprintf('%04o', fileperms($target) & 07777), 'R7 the target mode is untouched');
        $this->assertSame("ORIGINAL\n", file_get_contents($target), 'R7 the target content is untouched');
    }

    /* ══ R8 — a symlinked anchor ════════════════════════════════════════ */

    private function r8SymlinkedAnchor(): void
    {
        $this->fresh('r8');

        $target = $this->dir . '/r8-target.json';
        file_put_contents($target, '{"count":0,"head":"' . str_repeat('0', 64) . '"}');
        chmod($target, 0644);

        symlink($target, $this->anchor());

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGrantLedger::consumeOnce('token', 'up', 'nonce'),
            'R8 writing through a symlinked anchor is refused'
        );

        clearstatcache(true, $target);
        $this->assertSame('0644', sprintf('%04o', fileperms($target) & 07777), 'R8 the target mode is untouched');
    }

    /* ══ R9 — no window in which the file exists world-readable ══════════ */

    private function r9CreationWindow(): void
    {
        $this->fresh('r9');

        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce');

        clearstatcache(true, $this->ledger());
        $this->assertSame(
            '0600',
            sprintf('%04o', fileperms($this->ledger()) & 07777),
            'R9 the ledger ends up owner-only'
        );

        /* The mechanism is a umask around the creating `fopen`, so the file is 0600
         * from the instant it exists — there is no post-hoc chmod to observe. This
         * asserts the umask is restored, which a naive `umask(0077)` without a
         * `finally` would leave at 0077 and silently change the mode of every file
         * the process creates afterwards. */
        $probe = $this->dir . '/r9-probe';
        $handle = fopen($probe, 'c+b');
        fclose($handle);
        clearstatcache(true, $probe);

        $this->assertNotSame(
            '0600',
            sprintf('%04o', fileperms($probe) & 07777),
            'R9 the process umask was restored, not left at 0077'
        );
    }

    /* ══ R10 — a genuine legacy v1 chain must keep working ══════════════ */

    private function r10LegacyV1StillWorks(): void
    {
        $dir = $this->dir . '/r10';
        @mkdir($dir, 0700, true);

        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');

        $genesis = str_repeat('0', 64);
        $prev = $genesis;
        $lines = [];

        for ($i = 1; $i <= 3; $i++) {
            $record = [
                'seq' => $i,
                'key' => 'token:up:legacy' . $i,
                'token' => 'token',
                'direction' => 'up',
                'nonce' => 'legacy' . $i,
                'event' => 'grant_consumed',
                'pid' => 1,
                'ts' => '2026-12-01T00:00:00+00:00',
                'prev' => $prev,
            ];
            $record['hash'] = hash('sha256', $this->canonical($record));
            $prev = $record['hash'];
            $lines[] = json_encode($record, JSON_UNESCAPED_SLASHES);
        }

        $this->write($dir . '/grants.log', implode("\n", $lines) . "\n");
        $this->write($dir . '/anchor.json', json_encode([
            'count' => 3,
            'head' => $prev,
            'ts' => '2026-12-01T00:00:00+00:00',
        ]));

        $this->assertTrue(
            MigrationGrantLedger::integrityCheckPasses(),
            'R10 a chain that never had a v2 record still verifies — the compatibility policy survives'
        );

        $this->assertFalse(
            is_file($dir . '/migration-grants.v2'),
            'R10 no v2 marker was created while reading a legacy chain'
        );

        /* Appending a v2 record to it must work, and must create the marker. */
        MigrationGrantLedger::consumeOnce('token', 'up', 'appended');

        $this->assertTrue(MigrationGrantLedger::integrityCheckPasses(), 'R10 the mixed chain verifies');
        $this->assertTrue(
            is_file($dir . '/migration-grants.v2'),
            'R10 appending the first v2 record creates the version marker'
        );

        /* And from now on, an anchor without `sig` is tampering. */
        $anchor = json_decode($this->read($dir . '/anchor.json'), true);
        unset($anchor['sig']);
        $this->write($dir . '/anchor.json', json_encode($anchor));

        $this->assertFalse(
            MigrationGrantLedger::integrityCheckPasses(),
            'R10 once the marker exists, dropping `sig` from the anchor is detected'
        );
    }

    /* ══ R11 — the audit mirror cannot reach a database in console/test ══ */

    private function r11AuditMirrorIsolation(): void
    {
        /* The test suite itself runs in a console context, so the live answer here is
         * "disabled". The assertion is about the CONTRACT, not about this process:
         * a console run must not mirror, whatever DB_DATABASE happens to be. */
        $this->assertFalse(
            MigrationAudit::databaseMirrorEnabled(),
            'R11 the audit mirror is off in a console/test context'
        );

        /* And it can be pinned for a test that needs the other answer. */
        MigrationAudit::forceDatabaseMirror(true);
        $this->assertTrue(MigrationAudit::databaseMirrorEnabled(), 'R11 the seam can pin it on');

        MigrationAudit::forceDatabaseMirror(false);
        $this->assertFalse(MigrationAudit::databaseMirrorEnabled(), 'R11 and back off');

        MigrationAudit::forceDatabaseMirror(null);
        $this->assertFalse(
            MigrationAudit::databaseMirrorEnabled(),
            'R11 clearing the seam returns to the contextual answer'
        );

        /* Recording an entry still writes the FILE, which is the mandatory channel. */
        $path = $this->dir . '/r11-audit.log';
        MigrationAudit::usePath($path);

        try {
            MigrationAudit::record('grant_consumed', 'migration-x', 'up');

            $this->assertTrue(is_file($path), 'R11 the file channel still records with the mirror off');
            $this->assertContains('grant_consumed', (string) file_get_contents($path), 'R11 and holds the event');
        } finally {
            MigrationAudit::usePath(null);
        }
    }

    /* ══ R12 — a v2 record cannot be written without the marker ═════════ */

    private function r12MarkerIsRequiredForV2(): void
    {
        $this->fresh('r12');

        /* Make the marker impossible to create by occupying its path with a
         * DIRECTORY: `fopen(..., 'xb')` then fails, and the append must refuse
         * rather than write a key-signed record that no witness vouches for. */
        mkdir($this->dir . '/r12/migration-grants.v2', 0700, true);

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGrantLedger::consumeOnce('token', 'up', 'nonce'),
            'R12 a v2 append is refused when the version marker cannot be created'
        );

        /* The refusing path still CREATES the ledger file (fopen 'c+b' happens
         * before the marker is attempted), but it must remain EMPTY: no signed
         * record may exist without the witness that vouches for its version. */
        clearstatcache(true, $this->ledger());
        $size = is_file($this->ledger()) ? filesize($this->ledger()) : 0;

        $this->assertSame(0, $size, 'R12 no signed record was written without its witness');
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function fresh(string $tag): void
    {
        $dir = $this->dir . '/' . $tag;
        @mkdir($dir, 0700, true);

        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
    }

    private function ledger(): string
    {
        return dirname(MigrationGrantLedger::path()) . '/grants.log';
    }

    private function anchor(): string
    {
        return dirname(MigrationGrantLedger::path()) . '/anchor.json';
    }

    /**
     * Write a file the way the class would leave it: owner-only.
     *
     * `file_put_contents` creates 0666 under this runtime, which the read-path
     * guard now refuses — correctly. A fixture that forgot this would be measuring
     * the permission guard instead of the tamper it is setting up.
     */
    private function write(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        @chmod($path, 0600);
        clearstatcache(true, $path);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($path);
    }

    /** @return list<string> */
    private function lines(string $path): array
    {
        return array_values(array_filter(
            explode("\n", $this->read($path)),
            static fn (string $l): bool => trim($l) !== ''
        ));
    }

    private function canonical(array $record): string
    {
        unset($record['hmac'], $record['hash']);
        ksort($record);

        return (string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path . '/' . $entry;

            if (is_link($full)) {
                @unlink($full);
            } elseif (is_dir($full)) {
                $this->removeTree($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($path);
    }
}
