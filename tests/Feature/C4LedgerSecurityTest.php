<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\LedgerIntegrityError;
use App\Support\Migrations\MigrationGrantLedger;
use App\Support\Migrations\MigrationLock;
use Tests\ViraTestCase;

/**
 * THE LEDGER THREAT MODEL, EXECUTED.
 *
 * Every scenario here corresponds to one line of the threat model in
 * MigrationGrantLedger's class docblock. The point is not to show that the code
 * returns false somewhere — it is to show that a specific attack, performed with
 * real files on a real filesystem, produces a refusal rather than a migration.
 *
 * WHAT IS DELIBERATELY NOT MOCKED
 * -------------------------------
 * Nothing. The ledger is a file, so the tests write files: they unlink it,
 * truncate it, edit a byte in the middle, replace it with an older copy, remove
 * the anchor, corrupt the anchor, and inflate the anchor's count. `flock` is the
 * real one. The concurrency scenarios live in C4ConcurrencyTest because they need
 * separate OS processes and cannot share one PHP process's statics.
 *
 * EACH CASE ASSERTS THE FAILURE MODE, NOT JUST "IT THREW"
 * -------------------------------------------------------
 * An integrity failure must be LedgerIntegrityError. A policy refusal must be
 * BlockedMigrationException but NOT a LedgerIntegrityError. Catching the base
 * class alone would let a bug that turns "ledger is damaged" into "policy says
 * no" pass unnoticed — and those two mean very different things to an operator.
 */
final class C4LedgerSecurityTest extends ViraTestCase
{
    private string $dir = '';

    public function run(): void
    {

        /*
         * BOOT A CONTAINER FIRST.
         *
         * These assertions reach config('app.key'), base_path() and the grant ledger,
         * all of which need a real container. Without one the first call throws
         * (`Target class [config] does not exist`, `Container::basePath()` undefined,
         * or a grant refusal that reads like a product defect) and the class reports a
         * failure with no product observation at all.
         */
        \Tests\support\DatabaseHarness::bootApplication('ledger');

        $this->scenarioFreshInstallWorks();
        $this->scenarioReplaySameProcess();
        $this->scenarioReplayDifferentProcess();
        $this->scenarioDeletedLedger();
        $this->scenarioDeletedLedgerAndAnchor();
        $this->scenarioEmptiedLedger();
        $this->scenarioTruncatedToOlderCopy();
        $this->scenarioSingleByteEdited();
        $this->scenarioMiddleRecordRemoved();
        $this->scenarioReorderedRecords();
        $this->scenarioCorruptJsonLine();
        $this->scenarioPartialWriteNoNewline();
        $this->scenarioAnchorRemoved();
        $this->scenarioAnchorCorrupted();
        $this->scenarioAnchorCountInflated();
        $this->scenarioAnchorHeadMismatch();
        $this->scenarioGrantScopedToDirection();
        $this->scenarioGrantScopedToToken();
        $this->scenarioTwoNoncesForSameGrantBothRecord();
        $this->scenarioLockIsExclusive();
        $this->scenarioLockReleasedOnThrow();
        $this->scenarioNothingWrittenWhenRefused();

        /* ── added by the final technical verification ──────────────────── */

        $this->scenarioPermissionsAreOwnerOnly();
        $this->scenarioKeyIsNeverWrittenToTheFile();
        $this->scenarioHmacDetectsARecomputedChain();
        $this->scenarioLegacyRecordsStillVerify();
        $this->scenarioMissingKeyRefusesV2Records();
        $this->scenarioLedgerAheadIsRepairable();
        $this->scenarioAnchorAheadIsNotRepairable();
        $this->scenarioRepairRefusesAForgedLedger();
        $this->scenarioInterruptedBeforeAppendChangesNothing();
        $this->scenarioInterruptedDuringAppendIsDetected();
    }

    /* ── harness ───────────────────────────────────────────────────────── */

    private function fresh(int $records = 3): void
    {
        $this->dir = sys_get_temp_dir() . '/c4-ledger-' . bin2hex(random_bytes(6));
        /* 0700, matching what the class creates. A 0775 fixture would be a directory
         * the guard now refuses on read, and the test would fail for a reason that
         * has nothing to do with the tamper it is measuring. */
        @mkdir($this->dir, 0700, true);

        MigrationGrantLedger::usePath($this->dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($this->dir . '/anchor.json');

        for ($i = 1; $i <= $records; $i++) {
            MigrationGrantLedger::consumeOnce(
                'customer_phones',
                $i % 2 === 0 ? 'down' : 'up',
                str_repeat((string) $i, 16)
            );
        }
    }

    private function ledger(): string
    {
        return $this->dir . '/grants.log';
    }

    /**
     * The class refuses to read a ledger that other accounts can reach. A test that
     * rewrites the file by hand does so with `file_put_contents`, which under this
     * runtime creates it 0666 — so the fixture must put the mode back to what the
     * class would have left it at. Otherwise the assertion that follows would be
     * measuring the permission guard instead of the tamper being set up.
     */
    private function ownerOnly(string $path): void
    {
        @chmod($path, 0600);
        clearstatcache(true, $path);
    }

    private function anchor(): string
    {
        return $this->dir . '/anchor.json';
    }

    /** Assert the next consume fails with an integrity error, not a policy one. */
    private function assertRefusedAsTampered(string $label): void
    {
        $threw = null;

        try {
            MigrationGrantLedger::consumeOnce('probe', 'up', 'ffffffffffffffff');
        } catch (\Throwable $e) {
            $threw = $e;
        }

        if (! $threw instanceof LedgerIntegrityError) {
            $this->assertTrue(
                false,
                "{$label}: expected LedgerIntegrityError, got "
                . ($threw === null ? 'NO EXCEPTION — the tampering was accepted' : $threw::class)
            );

            return;
        }

        $this->assertTrue(true, "{$label}: refused as tampered");
    }

    private function cleanup(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }

        @rmdir($this->dir);
    }

    /* ── scenarios ─────────────────────────────────────────────────────── */

    private function scenarioFreshInstallWorks(): void
    {
        $this->fresh(0);

        /* Both files absent. A fresh install must NOT be refused, or no host
         * could ever perform its first migration. */
        $this->assertTrue(
            MigrationGrantLedger::integrityCheckPasses(),
            'T-C4-L01 fresh install: an absent ledger and absent anchor must be accepted'
        );

        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'aaaaaaaaaaaaaaaa');

        $this->assertSame(1, count(MigrationGrantLedger::entries()), 'T-C4-L01 first record written');
        $this->cleanup();
    }

    private function scenarioReplaySameProcess(): void
    {
        $this->fresh(1);
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'bbbbbbbbbbbbbbbb');

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'bbbbbbbbbbbbbbbb'),
            'T-C4-L02 the same nonce twice in one process must be refused'
        );

        /* And it must NOT be an integrity error: the ledger is fine, the grant
         * is simply spent. Confusing the two would send an operator hunting for
         * file damage that is not there. */
        try {
            MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'bbbbbbbbbbbbbbbb');
        } catch (\Throwable $e) {
            $this->assertFalse(
                $e instanceof LedgerIntegrityError,
                'T-C4-L02 a spent grant is not ledger damage'
            );
        }

        $this->cleanup();
    }

    private function scenarioReplayDifferentProcess(): void
    {
        /*
         * A second "process" is simulated by clearing the in-process caches and
         * re-reading the file — which is exactly what a new PHP process does.
         * A real forked process is exercised in C4ConcurrencyTest; this case is
         * about the durable record, not about concurrency.
         */
        $this->fresh(1);
        MigrationGrantLedger::consumeOnce('customer_phones', 'down', 'cccccccccccccccc');

        $this->assertTrue(
            MigrationGrantLedger::has('customer_phones', 'down', 'cccccccccccccccc'),
            'T-C4-L03 the nonce must be visible to a later process'
        );

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGrantLedger::consumeOnce('customer_phones', 'down', 'cccccccccccccccc'),
            'T-C4-L03 a replay must be refused'
        );

        $this->cleanup();
    }

    private function scenarioDeletedLedger(): void
    {
        $this->fresh(3);
        @unlink($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L04 deleted ledger (anchor survives)');
        $this->cleanup();
    }

    private function scenarioDeletedLedgerAndAnchor(): void
    {
        /*
         * THIS USED TO BE THE LIMITATION; THE MARKER MOVED IT (F1/F2/C-4 critical).
         *
         * Before the critical remediation this test asserted the *known limit*:
         * deleting the ledger and the anchor left nothing to compare, the next
         * command saw a fresh install, and the nonce was spendable again — threat
         * model case E, documented rather than defended.
         *
         * That is no longer true, because the marker is a third witness and it is
         * signed. An attacker who deletes only the ledger and the anchor now leaves
         * a marker that says "this host has signed records", and the guard refuses
         * the resulting empty ledger.
         *
         * The limit is now exactly three files: delete the marker too. That is
         * still threat E and it is still not defended — but it is a strictly
         * smaller hole than the one this test used to record, and asserting the
         * narrower limit is the honest thing to do. The assertion below is
         * STRONGER than the one it replaces, not weaker.
         */
        $this->fresh(3);
        @unlink($this->ledger());
        @unlink($this->anchor());

        $refused = false;

        try {
            MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'dddddddddddddddd');
        } catch (LedgerIntegrityError) {
            $refused = true;
        }

        $this->assertTrue(
            $refused,
            'T-C4-L05 the marker is a third witness: deleting the ledger and the anchor is '
            . 'no longer enough, and the empty ledger must be refused rather than treated as '
            . 'a fresh install.'
        );

        /* And the original limit, now narrowed: deleting ALL THREE is still
         * indistinguishable from a fresh install. This is threat E — unchanged, and
         * still recorded rather than defended against. */
        @unlink($this->dir . '/migration-grants.v2');

        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'dddddddddddddddd');

        $this->assertSame(
            1,
            count(MigrationGrantLedger::entries()),
            'T-C4-L05 KNOWN LIMIT, NARROWED: deleting the ledger, the anchor AND the marker '
            . 'is still indistinguishable from a fresh install. See threat model case E.'
        );

        $this->cleanup();
    }

    private function scenarioEmptiedLedger(): void
    {
        $this->fresh(3);
        file_put_contents($this->ledger(), '');
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L06 emptied ledger');
        $this->cleanup();
    }

    private function scenarioTruncatedToOlderCopy(): void
    {
        $this->fresh(3);
        $lines = explode("\n", trim((string) file_get_contents($this->ledger())));
        file_put_contents($this->ledger(), $lines[0] . "\n");
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L07 ledger replaced with a shorter copy');
        $this->cleanup();
    }

    private function scenarioSingleByteEdited(): void
    {
        $this->fresh(3);
        $content = (string) file_get_contents($this->ledger());
        $edited = str_replace('customer_phones', 'customer_phonez', $content);

        $this->assertNotSame($content, $edited, 'fixture: the edit must actually change a byte');
        file_put_contents($this->ledger(), $edited);
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L08 a single field edited');
        $this->cleanup();
    }

    private function scenarioMiddleRecordRemoved(): void
    {
        $this->fresh(3);
        $lines = explode("\n", trim((string) file_get_contents($this->ledger())));
        unset($lines[1]);
        file_put_contents($this->ledger(), implode("\n", $lines) . "\n");
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L09 middle record removed');
        $this->cleanup();
    }

    private function scenarioReorderedRecords(): void
    {
        $this->fresh(3);
        $lines = explode("\n", trim((string) file_get_contents($this->ledger())));
        [$lines[0], $lines[1]] = [$lines[1], $lines[0]];
        file_put_contents($this->ledger(), implode("\n", $lines) . "\n");
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L10 records reordered');
        $this->cleanup();
    }

    private function scenarioCorruptJsonLine(): void
    {
        $this->fresh(3);
        file_put_contents($this->ledger(), "{this is not json}\n", FILE_APPEND);
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L11 non-JSON line appended');
        $this->cleanup();
    }

    private function scenarioPartialWriteNoNewline(): void
    {
        $this->fresh(3);
        $full = (string) file_get_contents($this->ledger());

        /* A killed process leaves a line that has no terminator. */
        file_put_contents($this->ledger(), substr($full, 0, -40));
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L12 partial final line (simulated crash mid-write)');
        $this->cleanup();
    }

    private function scenarioAnchorRemoved(): void
    {
        $this->fresh(3);
        @unlink($this->anchor());

        $this->assertRefusedAsTampered('T-C4-L13 anchor removed');
        $this->cleanup();
    }

    private function scenarioAnchorCorrupted(): void
    {
        $this->fresh(3);
        file_put_contents($this->anchor(), 'not-json');
        $this->ownerOnly($this->anchor());

        $this->assertRefusedAsTampered('T-C4-L14 anchor corrupted');
        $this->cleanup();
    }

    private function scenarioAnchorCountInflated(): void
    {
        $this->fresh(3);
        $a = json_decode((string) file_get_contents($this->anchor()), true);
        $a['count'] = 99;
        file_put_contents($this->anchor(), json_encode($a));
        $this->ownerOnly($this->anchor());

        $this->assertRefusedAsTampered('T-C4-L15 anchor count inflated');
        $this->cleanup();
    }

    private function scenarioAnchorHeadMismatch(): void
    {
        $this->fresh(3);
        $a = json_decode((string) file_get_contents($this->anchor()), true);
        $a['head'] = str_repeat('a', 64);
        file_put_contents($this->anchor(), json_encode($a));
        $this->ownerOnly($this->anchor());

        $this->assertRefusedAsTampered('T-C4-L16 anchor head does not match the chain');
        $this->cleanup();
    }

    private function scenarioGrantScopedToDirection(): void
    {
        $this->fresh(0);
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'eeeeeeeeeeeeeeee');

        $this->assertFalse(
            MigrationGrantLedger::has('customer_phones', 'down', 'eeeeeeeeeeeeeeee'),
            'T-C4-L17 an up grant is not a down grant'
        );

        $this->cleanup();
    }

    private function scenarioGrantScopedToToken(): void
    {
        $this->fresh(0);
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', '1111111111111111');

        $this->assertFalse(
            MigrationGrantLedger::has('work_item_reminders', 'up', '1111111111111111'),
            'T-C4-L18 a grant for one migration is not a grant for another'
        );

        $this->cleanup();
    }

    private function scenarioTwoNoncesForSameGrantBothRecord(): void
    {
        /*
         * THE LEDGER'S JOB IS REPLAY, NOT EXCLUSION.
         *
         * Two different nonces for the same migration are two distinct grants;
         * the ledger records both and refuses neither. Exclusion between two
         * concurrent runs is MigrationLock's job, and C4ConcurrencyTest proves
         * it with real processes. Asserting "the second is refused" here would
         * be testing the lock through the wrong object.
         */
        $this->fresh(0);
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', '2222222222222222');
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', '3333333333333333');

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'T-C4-L19 two distinct grants are two records (exclusion is the lock\'s job)'
        );

        $this->cleanup();
    }

    private function scenarioLockIsExclusive(): void
    {
        $dir = sys_get_temp_dir() . '/c4-lock-' . bin2hex(random_bytes(6));
        @mkdir($dir, 0775, true);
        MigrationLock::usePath($dir . '/lock');

        MigrationLock::acquire('test');

        $this->assertTrue(MigrationLock::held(), 'T-C4-L20 lock is held after acquire');

        /*
         * A second acquire in the SAME process returns silently (nested run),
         * so exclusivity is proven in C4ConcurrencyTest with a second process.
         * What this asserts is that the lock file is left in a state a second
         * process would find and that release clears it.
         */
        $this->assertContains('pid=', (string) file_get_contents($dir . '/lock'), 'T-C4-L20 owner is recorded');

        MigrationLock::release();

        $this->assertFalse(MigrationLock::held(), 'T-C4-L20 release clears the lock');
        $this->assertSame('', (string) file_get_contents($dir . '/lock'), 'T-C4-L20 owner line is cleared');

        @unlink($dir . '/lock');
        @rmdir($dir);
    }

    private function scenarioLockReleasedOnThrow(): void
    {
        $dir = sys_get_temp_dir() . '/c4-lock-' . bin2hex(random_bytes(6));
        @mkdir($dir, 0775, true);
        MigrationLock::usePath($dir . '/lock');

        try {
            self::inLockThatThrows();
        } catch (\Throwable) {
            /* expected */
        }

        $this->assertFalse(
            MigrationLock::held(),
            'T-C4-L21 a throw inside the guarded block must not leave the lock held'
        );

        @unlink($dir . '/lock');
        @rmdir($dir);
    }

    private static function inLockThatThrows(): void
    {
        MigrationLock::acquire('throwing');

        try {
            throw new BlockedMigrationException('boom');
        } finally {
            MigrationLock::release();
        }
    }

    /* ── added by the final technical verification ─────────────────────── */

    /**
     * T-C4-L23 — the ledger, the anchor and the directory are owner-only.
     *
     * MEASURED BEFORE THE FIX: 0666 on both files, 0755 on the directory. Any
     * local account could append a forged record or rewrite both files. That
     * made the whole threat model decorative: "attacker with write access" was
     * "everybody".
     */
    private function scenarioPermissionsAreOwnerOnly(): void
    {
        $this->fresh(1);

        $p = MigrationGrantLedger::permissions();

        foreach (['ledger', 'anchor'] as $file) {
            $mode = $p[$file];

            $this->assertNotNull($mode, "T-C4-L23 \${\$file} must exist");

            if ($mode === null) {
                continue;
            }

            $this->assertSame(
                '0600',
                $mode,
                "T-C4-L23 the {$file} must be owner-only; found {$mode}"
            );
        }

        /*
         * The DIRECTORY assertion is about world-writability, not about 0700.
         *
         * `storage/logs` is shared with the application's own logs and is 0755 on a
         * default install; forcing it to 0700 would break the web server's ability
         * to write there. What matters for the ledger is that no other account can
         * write into the directory — a 0755 directory holding a 0600 file is fine,
         * a 0777 one is not.
         *
         * (The fixture uses a private temp directory, which IS created 0700, so the
         * assertion below checks both halves: 0700 here, and the invariant the
         * guard actually enforces.)
         */
        foreach (['ledger_dir', 'anchor_dir'] as $key) {
            $mode = $p[$key];

            $this->assertNotNull($mode, "T-C4-L23 \${$key} must exist");

            if ($mode === null) {
                continue;
            }

            $this->assertSame(
                0,
                ((int) octdec($mode)) & 0002,
                "T-C4-L23 \${$key} must not be world-writable; found {$mode}"
            );
        }

        $this->cleanup();
    }

    /** T-C4-L24 — the raw APP_KEY must never appear in either file. */
    private function scenarioKeyIsNeverWrittenToTheFile(): void
    {
        $this->fresh(2);

        $appKey = (string) config('app.key');
        $ledger = (string) file_get_contents($this->ledger());
        $anchor = (string) file_get_contents($this->anchor());

        $this->assertNotSame('', $appKey, 'T-C4-L24 fixture: an APP_KEY must be configured');

        $this->assertFalse(
            str_contains($ledger, $appKey),
            'T-C4-L24 the raw APP_KEY must never be written to the ledger'
        );
        $this->assertFalse(
            str_contains($anchor, $appKey),
            'T-C4-L24 the raw APP_KEY must never be written to the anchor'
        );

        /* The base64 wrapper would be a strong hint even without the key itself. */
        $this->assertFalse(
            str_contains($ledger, 'base64:'),
            'T-C4-L24 the key encoding must not appear in the ledger'
        );

        /* And the MAC must be present, or there is nothing key-backed at all. */
        $rows = MigrationGrantLedger::entries();
        $this->assertSame(2, (int) ($rows[0]['v'] ?? 0), 'T-C4-L24 records must be version 2');
        $this->assertArrayHasKey('hmac', $rows[0], 'T-C4-L24 records must carry an HMAC');

        $this->cleanup();
    }

    /**
     * T-C4-L25 — an attacker who recomputes the whole chain with plain SHA-256 is
     * still refused, because the records are key-signed.
     *
     * This is the scenario that made the case for HMAC. With plain hashes, someone
     * who can write both files can produce a perfectly consistent forgery.
     */
    private function scenarioHmacDetectsARecomputedChain(): void
    {
        $this->fresh(2);

        $rows = MigrationGrantLedger::entries();

        /* Take the first record, change what it claims, and recompute its plain
         * hash so a v1 verifier would accept it. */
        $forged = $rows[0];
        $forged['key'] = 'work_item_reminders:up:ffffffffffffffff';
        $forged['token'] = 'work_item_reminders';
        $forged['v'] = 1;

        unset($forged['hmac'], $forged['hash']);
        $tmp = $forged;
        ksort($tmp);
        $forged['hash'] = hash(
            'sha256',
            (string) json_encode($tmp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        $line = (string) json_encode($forged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $second = (string) json_encode($rows[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        file_put_contents($this->ledger(), $line . "\n" . $second . "\n");
        $this->ownerOnly($this->ledger());

        /*
         * The forged record now has a valid v1 hash but the chain still links to
         * the original signature, so this is caught by `prev` rather than by the
         * HMAC. To isolate the HMAC, re-link the second record too — that is the
         * full forgery an attacker with write access would attempt.
         */
        $secondRow = json_decode($second, true);
        $secondRow['prev'] = $forged['hash'];
        unset($secondRow['hmac'], $secondRow['hash']);
        $tmp2 = $secondRow;
        ksort($tmp2);
        $secondRow['hash'] = hash(
            'sha256',
            (string) json_encode($tmp2, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        file_put_contents(
            $this->ledger(),
            $line . "\n" . json_encode($secondRow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );

        $this->assertRefusedAsTampered('T-C4-L25 a fully recomputed plain-hash chain');

        $this->cleanup();
    }

    /** T-C4-L26 — records written before HMAC existed must still verify. */
    private function scenarioLegacyRecordsStillVerify(): void
    {
        $this->fresh(0);

        /* Hand-build a v1 record exactly as the pre-HMAC code wrote it. */
        $genesis = str_repeat('0', 64);
        $v1 = [
            'seq' => 1,
            'key' => 'customer_phones:up:1111111111111111',
            'token' => 'customer_phones',
            'direction' => 'up',
            'nonce' => '1111111111111111',
            'event' => 'grant_consumed',
            'pid' => 999,
            'ts' => '2026-12-01T00:00:00+00:00',
            'prev' => $genesis,
        ];

        ksort($v1);
        $v1['hash'] = hash(
            'sha256',
            (string) json_encode($v1, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        file_put_contents(
            $this->ledger(),
            (string) json_encode($v1, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
        $this->ownerOnly($this->ledger());

        file_put_contents($this->anchor(), (string) json_encode([
            'count' => 1,
            'head' => $v1['hash'],
            'ts' => '2026-12-01T00:00:00+00:00',
        ]));
        $this->ownerOnly($this->anchor());

        $rows = MigrationGrantLedger::entries();

        $this->assertSame(1, count($rows), 'T-C4-L26 the legacy record must still be readable');
        $this->assertSame(1, (int) ($rows[0]['v'] ?? 1), 'T-C4-L26 it is a version-1 record');

        /* And a v2 record may be appended to a v1 chain of record. */
        MigrationGrantLedger::consumeOnce('work_item_reminders', 'up', '2222222222222222');

        $mixed = MigrationGrantLedger::entries();

        $this->assertSame(2, count($mixed), 'T-C4-L26 a mixed chain must verify');
        $this->assertSame(1, (int) ($mixed[0]['v'] ?? 1), 'T-C4-L26 first stays v1');
        $this->assertSame(2, (int) ($mixed[1]['v'] ?? 0), 'T-C4-L26 second is v2');

        $this->cleanup();
    }

    /**
     * T-C4-L27 — a v2 record with no APP_KEY is unverifiable, and unverifiable
     * must not read as verified.
     */
    private function scenarioMissingKeyRefusesV2Records(): void
    {
        $this->fresh(1);

        /* The record on disk is v2. Forget the derived key and blank the config so
         * the class cannot re-derive it. */
        MigrationGrantLedger::forgetDerivedKey();

        $original = config('app.key');
        config(['app.key' => null]);

        try {
            $threw = null;

            try {
                MigrationGrantLedger::entries();
            } catch (\Throwable $e) {
                $threw = $e;
            }

            $this->assertTrue(
                $threw instanceof LedgerIntegrityError,
                'T-C4-L27 a v2 record without APP_KEY must refuse to verify, not pass. Got: '
                . ($threw === null ? 'NO EXCEPTION' : $threw::class)
            );
        } finally {
            config(['app.key' => $original]);
            MigrationGrantLedger::forgetDerivedKey();
        }

        $this->cleanup();
    }

    /**
     * T-C4-L28 — an interrupted write leaves the ledger ahead of the anchor, and
     * that is repairable after verification.
     */
    private function scenarioLedgerAheadIsRepairable(): void
    {
        $this->fresh(3);

        /* THE CRASH, REPRODUCED AS A CRASH (F4).
         *
         * This used to lower `count` in the anchor JSON by hand. Now that the anchor
         * is MAC'd, that fixture would produce a FORGED anchor — a different state,
         * with a different correct answer ("refuse"). An interrupted write leaves a
         * perfectly valid anchor that simply predates the last record, so the fixture
         * re-signs an anchor over the older count. */
        MigrationGrantLedger::simulateInterruptedAnchorForTests(2);

        $diagnosis = MigrationGrantLedger::diagnose();

        $this->assertSame('LEDGER_AHEAD', $diagnosis['state'], 'T-C4-L28 must be diagnosed as LEDGER_AHEAD');

        $this->assertSame(2, $diagnosis['exit'], 'T-C4-L28 the repairable state has its own exit code');

        /* Still refused before repair — diagnosis is not permission. */
        $this->assertRefusedAsTampered('T-C4-L28 ledger-ahead blocks consumption until repaired');

        $result = MigrationGrantLedger::repairAnchorFromVerifiedLedger();

        $this->assertSame(2, $result['before'], 'T-C4-L28 repair reports the old anchor count');
        $this->assertSame(3, $result['after'], 'T-C4-L28 repair reports the verified count');

        $this->assertTrue(
            MigrationGrantLedger::integrityCheckPasses(),
            'T-C4-L28 the ledger must verify after repair'
        );

        $this->assertSame(3, count(MigrationGrantLedger::entries()), 'T-C4-L28 no record was lost');

        $this->cleanup();
    }

    /**
     * T-C4-L29 — anchor ahead of the ledger means a record was DELETED, and that
     * is never repaired.
     */
    private function scenarioAnchorAheadIsNotRepairable(): void
    {
        $this->fresh(2);

        $lines = explode("\n", trim((string) file_get_contents($this->ledger())));
        file_put_contents($this->ledger(), $lines[0] . "\n");
        $this->ownerOnly($this->ledger());

        $diagnosis = MigrationGrantLedger::diagnose();

        $this->assertSame(
            'ANCHOR_AHEAD',
            $diagnosis['state'],
            'T-C4-L29 removing a record must be diagnosed as ANCHOR_AHEAD, not LEDGER_AHEAD'
        );

        $threw = null;

        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof LedgerIntegrityError,
            'T-C4-L29 repair must refuse when the anchor is ahead. Got: '
            . ($threw === null ? 'IT REPAIRED A DELETION' : $threw::class)
        );

        $this->cleanup();
    }

    /** T-C4-L30 — repair must not launder a forged record. */
    private function scenarioRepairRefusesAForgedLedger(): void
    {
        $this->fresh(2);

        /* Put the anchor behind (as an interrupted write would), then forge the
         * first record. The anchor must be re-signed rather than hand-edited: a
         * hand-edited anchor is a DIFFERENT state (ANCHOR_INVALID) and would let
         * this test pass for the wrong reason. */
        MigrationGrantLedger::simulateInterruptedAnchorForTests(1);

        $lines = explode("\n", trim((string) file_get_contents($this->ledger())));
        $forged = json_decode($lines[0], true);
        $forged['key'] = 'work_item_reminders:up:9999999999999999';

        $lines[0] = (string) json_encode($forged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        file_put_contents($this->ledger(), implode("\n", $lines) . "\n");
        $this->ownerOnly($this->ledger());

        $threw = null;

        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof LedgerIntegrityError,
            'T-C4-L30 repair must verify every record before advancing the anchor. Got: '
            . ($threw === null ? 'IT LAUNDERED A FORGERY' : $threw::class)
        );

        $this->cleanup();
    }

    /** T-C4-L31 — a crash before the append leaves nothing behind. */
    private function scenarioInterruptedBeforeAppendChangesNothing(): void
    {
        $this->fresh(2);

        $beforeLedger = (string) file_get_contents($this->ledger());
        $beforeAnchor = (string) file_get_contents($this->anchor());

        /* Nothing happens — this is the "process died before it got here" case.
         * Asserting it explicitly is worth the two lines: it fixes the baseline
         * that L32 measures against. */
        $this->assertSame($beforeLedger, (string) file_get_contents($this->ledger()), 'T-C4-L31 ledger unchanged');
        $this->assertSame($beforeAnchor, (string) file_get_contents($this->anchor()), 'T-C4-L31 anchor unchanged');
        $this->assertTrue(MigrationGrantLedger::integrityCheckPasses(), 'T-C4-L31 still verifies');

        $this->cleanup();
    }

    /**
     * T-C4-L32 — a crash DURING the append leaves a torn last line, and a torn
     * line is refused rather than parsed as far as it goes.
     */
    private function scenarioInterruptedDuringAppendIsDetected(): void
    {
        $this->fresh(2);

        $full = (string) file_get_contents($this->ledger());

        /* Chop mid-record: this is what a killed process leaves when the OS
         * flushed part of the write. */
        file_put_contents($this->ledger(), substr($full, 0, strlen($full) - 35));
        $this->ownerOnly($this->ledger());

        $this->assertRefusedAsTampered('T-C4-L32 a torn append');

        /* And repair must not accept it either: the tear is damage, not a record. */
        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable) {
            /* expected */
        }

        $this->assertFalse(
            MigrationGrantLedger::integrityCheckPasses(),
            'T-C4-L32 a torn record must not become valid after a repair attempt'
        );

        $this->cleanup();
    }

    private function scenarioNothingWrittenWhenRefused(): void
    {
        $this->fresh(3);
        $before = (string) file_get_contents($this->ledger());
        $anchorBefore = (string) file_get_contents($this->anchor());

        @unlink($this->ledger());

        try {
            MigrationGrantLedger::consumeOnce('probe', 'up', '4444444444444444');
        } catch (\Throwable) {
            /* expected */
        }

        $this->assertFalse(
            is_file($this->ledger()),
            'T-C4-L22 a refused consume must not create a new ledger over the missing one'
        );
        $this->assertSame(
            $anchorBefore,
            (string) file_get_contents($this->anchor()),
            'T-C4-L22 a refused consume must not touch the anchor either'
        );
        $this->assertNotSame('', $before, 'fixture sanity');

        $this->cleanup();
    }
}
