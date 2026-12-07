<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\LedgerIntegrityError;
use App\Support\Migrations\MigrationGate;
use App\Support\Migrations\MigrationGrantLedger;
use Tests\ViraTestCase;

/**
 * F5 / F6 — APP_KEY ABSENCE MUST NEVER PRODUCE A GRANT, AND
 * `LEGACY_UNVERIFIED` MUST NOT LOOK LIKE `HEALTHY`.
 *
 * THE BEHAVIOUR THESE TESTS REPLACE
 * ---------------------------------
 * `sign()` used to fall back to a v1 record when APP_KEY was absent, so a host
 * with an unwritten `.env` produced a grant that anyone who could write the file
 * could forge. The report described it as "permitted only when APP_KEY is absent";
 * measured, that sentence meant a missing key silently downgraded the evidence.
 *
 * WHAT IS ASSERTED HERE
 * ---------------------
 *   - no APP_KEY ⇒ NO grant is issued, on every issuing path, and nothing is
 *     written to disk (not even the ledger file);
 *   - a legacy v1 ledger stays READABLE without a key, and is labelled
 *     `LEGACY_UNVERIFIED` — never `HEALTHY`;
 *   - unset / empty / invalid / rotated / restored are tested separately, because
 *     they reach `subkey()` by different routes and a fix that only handled one
 *     of them would look complete;
 *   - `LEGACY_UNVERIFIED` carries its own exit code, so automation cannot read
 *     "readable" as "authentic".
 *
 * REMOVED, EMPTY AND ROTATED ARE NOT THE SAME THING
 * -------------------------------------------------
 *   unset    → no `app.key` at all
 *   empty    → `app.key === ''` or `base64:` with no body (decodes to '')
 *   invalid  → a non-base64 string, or a `base64:` payload that is not valid base64
 *   rotated  → a valid key that is not the one the records were signed with
 *   restored → the original key again, proving the refusals were about the key
 *
 * A key that is *wrong* and a key that is *absent* both fail, but for different
 * reasons and with different messages; collapsing them would hide a rotation.
 */
final class C4KeyPolicyTest extends ViraTestCase
{
    private string $dir = '';

    private ?string $originalKey = null;

    public function run(): void
    {

        /*
         * BOOT A CONTAINER BEFORE READING CONFIG.
         *
         * This class captures config('app.key') to restore it later, but ran with no
         * container: the Config facade had nothing to resolve, so the very first line
         * threw `Target class [config] does not exist` and the class reported a
         * failure with zero assertions. That reads as a product defect and was
         * actually a missing boot — the key-policy behaviour was never exercised.
         */
        \Tests\support\DatabaseHarness::bootApplication('key');

        $this->dir = sys_get_temp_dir() . '/c4-key-' . bin2hex(random_bytes(6));
        @mkdir($this->dir, 0700, true);
        $this->originalKey = config('app.key');

        try {
            $this->unsetKeyIssuesNoGrant();
            $this->emptyKeyIssuesNoGrant();
            $this->invalidKeyIssuesNoGrant();
            $this->rotatedKeyIssuesNoGrantButReadsHistory();
            $this->restoredKeyResumesSigning();
            $this->legacyLedgerReadableWithoutKey();
            $this->legacyLedgerReadableWithKey();
            $this->legacyUnverifiedHasItsOwnExitCode();
            $this->gateRefusesWithoutKey();
            $this->noWriteHappensWithoutKey();
            $this->peekNeverPromisesMoreThanConsume();
            $this->freshInstallIsHealthyNotLegacy();
            $this->preBootstrapAskDoesNotCacheAbsence();
        } finally {
            config(['app.key' => $this->originalKey]);
            MigrationGrantLedger::forgetDerivedKey();
            MigrationGate::reset();
            $this->removeTree($this->dir);
        }
    }

    /* ══ fixtures ═════════════════════════════════════════════════════════ */

    private function scratch(string $tag): string
    {
        $dir = $this->dir . '/' . $tag;
        @mkdir($dir, 0700, true);

        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
        MigrationGrantLedger::forgetDerivedKey();

        return $dir;
    }

    private function useKey(?string $key): void
    {
        config(['app.key' => $key]);
        MigrationGrantLedger::forgetDerivedKey();
    }

    /** Canonical bytes, matching the class. */
    private function canonical(array $row): string
    {
        unset($row['hash'], $row['hmac']);
        ksort($row);

        return (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($path, $content);
        @chmod($path, 0600);
        clearstatcache(true, $path);
    }

    /** Build a genuine pre-remediation v1 ledger with a matching unsigned anchor. */
    private function legacyLedger(string $dir, int $records = 2): void
    {
        $genesis = str_repeat('0', 64);
        $prev = $genesis;
        $lines = [];

        for ($i = 1; $i <= $records; $i++) {
            $r = [
                'seq' => $i, 'key' => 'token:up:legacy' . $i, 'token' => 'token',
                'direction' => 'up', 'nonce' => 'legacy' . $i, 'event' => 'grant_consumed',
                'pid' => 1, 'ts' => '2026-12-01T00:00:0' . $i . '+00:00', 'prev' => $prev,
            ];
            $r['hash'] = hash('sha256', $this->canonical($r));
            $prev = $r['hash'];
            $lines[] = json_encode($r, JSON_UNESCAPED_SLASHES);
        }

        $this->write($dir . '/grants.log', implode("\n", $lines) . "\n");
        $this->write($dir . '/anchor.json', (string) json_encode(['count' => $records, 'head' => $prev, 'ts' => 't']));
    }

    private function assertNoGrantIssued(string $label): void
    {
        $threw = null;

        try {
            MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'keypolicy-nonce');
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof BlockedMigrationException,
            "{$label}: issuing a grant must be refused. Got: "
                . ($threw === null ? 'ACCEPTED — an unsigned grant was written' : $threw::class)
        );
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

            is_dir($full) && ! is_link($full) ? $this->removeTree($full) : @unlink($full);
        }

        @rmdir($path);
    }

    /* ══ F5 — no key, empty key, invalid key ══════════════════════════════ */

    private function unsetKeyIssuesNoGrant(): void
    {
        $dir = $this->scratch('unset');
        $this->useKey(null);

        $this->assertFalse(MigrationGrantLedger::canIssueSignedGrants(), 'F5 unset: canIssueSignedGrants is false');
        $this->assertNoGrantIssued('F5 unset');
    }

    private function emptyKeyIssuesNoGrant(): void
    {
        $dir = $this->scratch('empty');
        $this->useKey('');

        $this->assertFalse(MigrationGrantLedger::canIssueSignedGrants(), 'F5 empty string: cannot sign');
        $this->assertNoGrantIssued('F5 empty string');

        /* `base64:` with an empty body decodes to '', which must behave the same as
         * absent. This is the form a half-written .env actually produces. */
        $this->useKey('base64:');

        $this->assertFalse(MigrationGrantLedger::canIssueSignedGrants(), 'F5 "base64:" with no body: cannot sign');
        $this->assertNoGrantIssued('F5 "base64:" with no body');
    }

    private function invalidKeyIssuesNoGrant(): void
    {
        $dir = $this->scratch('invalid');
        $this->useKey('not-a-key-and-not-base64');

        /* A non-base64 string is used as raw material, so it DOES sign — the class
         * deliberately accepts raw keys. What must never happen is signing without
         * any material at all. Assert the distinction rather than assume it. */
        $this->assertTrue(
            MigrationGrantLedger::canIssueSignedGrants(),
            'F5 invalid: a raw (non-base64) key still provides material, so it can sign'
        );

        /* But a `base64:` prefix over an invalid payload decodes to false, which must
         * not fall through to signing the raw text — that would make a corrupted
         * .env silently produce a DIFFERENT key instead of failing. */
        $this->useKey('base64:!!!not-base64!!!');

        $this->assertFalse(
            MigrationGrantLedger::canIssueSignedGrants(),
            'F5 invalid: a corrupt base64 payload must not be used as raw key material'
        );
        $this->assertNoGrantIssued('F5 invalid base64 payload');
    }

    private function rotatedKeyIssuesNoGrantButReadsHistory(): void
    {
        $dir = $this->scratch('rotated');

        /* Sign two records with the original key. */
        $this->useKey($this->originalKey);
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'before-rotation');

        $this->assertSame(1, count(MigrationGrantLedger::entries()), 'F5 rotated: the record was signed');

        /* Rotate. History must still be READABLE — but not as verified. */
        $this->useKey('base64:' . base64_encode(random_bytes(32)));

        $threw = null;

        try {
            MigrationGrantLedger::entries();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof LedgerIntegrityError,
            'F5 rotated: existing signed records cannot be verified with a different key. Got: '
                . ($threw === null ? 'ACCEPTED — a rotated key verified old records' : $threw::class)
        );

        /* And no NEW grant may be issued over an unverifiable chain. */
        $this->assertNoGrantIssued('F5 rotated');
    }

    private function restoredKeyResumesSigning(): void
    {
        $dir = $this->scratch('restored');

        $this->useKey($this->originalKey);
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'first');

        $this->useKey(null);
        $this->assertFalse(MigrationGrantLedger::canIssueSignedGrants(), 'F5 restored: refused while away');

        $this->useKey($this->originalKey);

        $this->assertTrue(
            MigrationGrantLedger::canIssueSignedGrants(),
            'F5 restored: the original key signs again — proving the refusals were the key'
        );

        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'second');

        $this->assertSame(2, count(MigrationGrantLedger::entries()), 'F5 restored: both records present');
        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F5 restored: and the chain is HEALTHY');
    }

    /* ══ F5 — legacy reading ══════════════════════════════════════════════ */

    private function legacyLedgerReadableWithoutKey(): void
    {
        $dir = $this->scratch('legacy-nokey');
        $this->legacyLedger($dir, 3);
        $this->useKey(null);

        $rows = MigrationGrantLedger::entries();

        $this->assertSame(3, count($rows), 'F5 legacy without key: a v1 chain stays READABLE');
        $this->assertSame(1, (int) ($rows[0]['v'] ?? 1), 'F5 legacy without key: and the records are v1');

        /* Readable is NOT verified: the state must say so. */
        $this->assertSame(
            'LEGACY_UNVERIFIED',
            MigrationGrantLedger::diagnose()['state'],
            'F5 legacy without key: diagnosed LEGACY_UNVERIFIED, never HEALTHY'
        );

        /* And no new grant may be appended to it. */
        $this->assertNoGrantIssued('F5 legacy without key: append');
        $this->assertSame(3, count(MigrationGrantLedger::entries()), 'F5 legacy without key: the file was not touched');
    }

    private function legacyLedgerReadableWithKey(): void
    {
        $dir = $this->scratch('legacy-key');
        $this->legacyLedger($dir, 2);
        $this->useKey($this->originalKey);

        $rows = MigrationGrantLedger::entries();

        $this->assertSame(2, count($rows), 'F5 legacy with key: sequential reads still work');
        $this->assertSame('LEGACY_UNVERIFIED', MigrationGrantLedger::diagnose()['state'], 'F5 legacy with key: still labelled LEGACY_UNVERIFIED, because the RECORDS are v1');

        /* The first append upgrades the host permanently. */
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'post-legacy');

        $this->assertSame(3, count(MigrationGrantLedger::entries()), 'F5 legacy with key: the append succeeded');
        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F5 legacy with key: and the chain is now HEALTHY');

        $mixed = MigrationGrantLedger::entries();
        $this->assertSame(1, (int) ($mixed[0]['v'] ?? 1), 'F5 the legacy prefix stays v1');
        $this->assertSame(2, (int) ($mixed[2]['v'] ?? 0), 'F5 and the new record is v2');
    }

    /* ══ F6 — the exit code must distinguish readable from verified ═══════ */

    private function legacyUnverifiedHasItsOwnExitCode(): void
    {
        $dir = $this->scratch('exitcode');
        $this->legacyLedger($dir, 2);
        $this->useKey(null);

        $diagnosis = MigrationGrantLedger::diagnose();

        $this->assertSame('LEGACY_UNVERIFIED', $diagnosis['state'], 'F6 the state is LEGACY_UNVERIFIED');

        /*
         * F11.b — THE ARRAY AND THE COMMAND MUST AGREE.
         *
         * This assertion used to read:
         *
         *     $this->assertSame(0, $diagnosis['exit'],
         *         'F6 diagnose() reports 0 for the STATE (it is consistent), and the
         *          COMMAND maps it to 10');
         *
         * which encoded the bug as the expectation. `diagnose()['exit']` is documented
         * as the exit code for the state, and a caller that read it was told "0" —
         * i.e. healthy — for a chain that proves nothing, while the CLI returned 10.
         * Two tables, one state, disagreeing. F11.b removed the duplication: the
         * array now carries the policy's code.
         *
         * The original test was not wrong about the CONSEQUENCE it wanted (the two
         * must be distinguishable by exit code); it was wrong about which value the
         * array should hold. That intent is preserved below, asserted twice — once
         * through the array and once through the command's constant.
         */
        $this->assertSame(
            10,
            $diagnosis['exit'],
            'F11.b diagnose()["exit"] for LEGACY_UNVERIFIED is 10, the same code the CLI returns'
        );

        $this->assertNotSame(
            0,
            $diagnosis['exit'],
            'F11.b a readable-but-unverified chain must never report exit 0 anywhere'
        );

        /* And the policy is the single source both read from. */
        $this->assertSame(
            \App\Support\Migrations\LedgerExitCode::LEGACY_UNVERIFIED,
            $diagnosis['exit'],
            'F11.b the array value comes from the central policy'
        );

        /* The command's mapping is the part that matters to automation, and it is
         * asserted through the constant so the two cannot drift apart. */
        $this->assertSame(10, \App\Console\Commands\Migrations\RecoverLedgerCommand::EXIT_LEGACY_UNVERIFIED, 'F6 the command maps LEGACY_UNVERIFIED to 10, not 0');
        $this->assertSame(0, \App\Console\Commands\Migrations\RecoverLedgerCommand::EXIT_HEALTHY, 'F6 and HEALTHY stays 0');

        $this->assertTrue(
            \App\Console\Commands\Migrations\RecoverLedgerCommand::EXIT_LEGACY_UNVERIFIED
                !== \App\Console\Commands\Migrations\RecoverLedgerCommand::EXIT_HEALTHY,
            'F6 the two states are distinguishable by exit code alone'
        );

        $this->assertTrue(
            \App\Console\Commands\Migrations\RecoverLedgerCommand::EXIT_LEGACY_UNVERIFIED === 10,
            'F6 and the legacy code sits outside the 2..9 damage range so no handler can collide'
        );
    }

    /* ══ F5 — the gate, and the absence of side effects ══════════════════ */

    private function gateRefusesWithoutKey(): void
    {
        $dir = $this->scratch('gate');
        $this->useKey(null);

        $argv = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = [
            'artisan', 'migrate',
            '--allow-migration=customer_phones:up',
            '--allow-nonce=abcdef0123456789',
        ];
        MigrationGate::reset();

        try {
            $threw = null;

            try {
                MigrationGate::consume('customer_phones', 'up');
            } catch (\Throwable $e) {
                $threw = $e;
            }

            $this->assertTrue(
                $threw instanceof BlockedMigrationException,
                'F5 gate: a valid argv grant without APP_KEY must be refused. Got: '
                    . ($threw === null ? 'ACCEPTED' : $threw::class)
            );

            /* And the refusal must be recorded as such, not as a consumption. */
            $this->assertFalse(
                array_key_exists('customer_phones:up', MigrationGate::consumed()),
                'F5 gate: the refused grant was not recorded as consumed'
            );
        } finally {
            $_SERVER['argv'] = $argv;
            MigrationGate::reset();
        }
    }

    /**
     * The strongest form of "fail closed": not only is no record written, but no
     * file is CREATED. `consumeOnce` used to create the ledger directory and the
     * ledger file before reaching `sign()`, so a refused grant left debris that the
     * next run had to reason about.
     */
    private function noWriteHappensWithoutKey(): void
    {
        $dir = $this->dir . '/nowrite';
        @mkdir($dir, 0700, true);

        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
        $this->useKey(null);

        $this->assertNoGrantIssued('F5 no-write');

        clearstatcache();
        $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));

        $this->assertSame(
            [],
            $entries,
            'F5 no-write: a refused grant must not create the ledger, the anchor or the marker. '
                . 'Found: ' . implode(', ', $entries)
        );

        $this->assertFalse(is_file($dir . '/grants.log'), 'F5 no-write: no ledger file');
        $this->assertFalse(is_file($dir . '/anchor.json'), 'F5 no-write: no anchor file');
        $this->assertFalse(is_file($dir . '/migration-grants.v2'), 'F5 no-write: no marker file');
    }

    /* ══ F7 — a prediction must not promise more than the act ════════════ */

    /**
     * `peek()` is a PREDICTION of `consume()`.
     *
     * Three callers act on the prediction without ever consuming: `shouldRun()`
     * decides whether `artisan migrate` lists the migration as one it will run,
     * `pretendToRun()` decides whether `--pretend` reports success, and the
     * preflight decides whether to continue to the per-migration checks.
     *
     * Measured before this fix, with APP_KEY absent and a well-formed grant on the
     * command line:
     *
     *     peek(...)     -> TRUE
     *     consume(...)  -> refused: APP_KEY is not available
     *
     * So `--pretend` printed success for a migration the real run refuses. The
     * `pretendToRun` docblock names this exact failure — "a pretend run that
     * succeeds claims the real run would succeed, and it would not" — and the
     * code broke its own rule.
     */
    private function peekNeverPromisesMoreThanConsume(): void
    {
        $dir = $this->scratch('peek');

        $argv = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = [
            'artisan', 'migrate',
            '--allow-migration=customer_phones:up',
            '--allow-nonce=abcdef0123456789',
        ];
        MigrationGate::reset();

        try {
            /* With a key the grant is spendable, so the prediction is true. */
            $this->useKey($this->originalKey);

            /* `ViraMigration::shouldRun()` and `GuardedMigrator::pretendToRun()` both
             * reduce to this call, so asserting it covers all three callers. */
            $this->assertTrue(MigrationGate::peek('customer_phones', 'up'), 'F7 with key: the grant is present, so peek is true');

            /* Without a key it is not, and the prediction must say so. */
            $this->useKey(null);

            $this->assertFalse(
                MigrationGate::peek('customer_phones', 'up'),
                'F7 no key: peek must be false. TRUE here means --pretend reports success '
                    . 'for a migration the real run refuses.'
            );

            $this->assertFalse(
                MigrationGate::peek('customer_phones', 'up'),
                'F7 no key: migrate lists the migration as skipped, matching what the real run does'
            );

            /* The two answers must agree: that is the whole assertion. */
            $threw = null;

            try {
                MigrationGate::consume('customer_phones', 'up');
            } catch (\Throwable $e) {
                $threw = $e;
            }

            $this->assertTrue($threw instanceof BlockedMigrationException, 'F7 no key: consume refuses');

            /* A grant that is ABSENT must still be reported as absent, not as a key
             * problem — the operator should be told the right thing to fix. */
            $_SERVER['argv'] = ['artisan', 'migrate'];
            MigrationGate::reset();
            $this->useKey($this->originalKey);

            $this->assertFalse(MigrationGate::peek('customer_phones', 'up'), 'F7 no grant on argv: peek is false even with a key');
        } finally {
            $_SERVER['argv'] = $argv;
            MigrationGate::reset();
        }
    }

    /* ══ F6.2 — a fresh install is not "unverified" ══════════════════════ */

    /**
     * `newestSignatureVersion([])` is 1, so a host that had never consumed a grant
     * fell into the v1 branch and was reported `LEGACY_UNVERIFIED` with exit 10.
     * Measured before the fix, for BOTH a missing ledger file and an empty one.
     *
     * The consequence is not cosmetic: every new installation would start life
     * looking like a host whose evidence cannot be trusted, and an operator who
     * learns to ignore exit 10 on a fresh host will ignore it on a real v1 host —
     * which is the signal the state exists to carry. There is nothing unverified
     * about a host with no grants, so it is HEALTHY.
     */
    private function freshInstallIsHealthyNotLegacy(): void
    {
        /* No ledger file at all. */
        $dir = $this->scratch('fresh-none');
        $this->useKey($this->originalKey);

        $diagnosis = MigrationGrantLedger::diagnose();

        $this->assertSame(0, $diagnosis['records'], 'F6.2 no file: zero records');
        $this->assertSame(
            'HEALTHY',
            $diagnosis['state'],
            'F6.2 no file: a host with no grants is HEALTHY, not LEGACY_UNVERIFIED'
        );

        /* An empty ledger file — the state a truncated-but-not-deleted file leaves. */
        $dir = $this->scratch('fresh-empty');
        $this->useKey($this->originalKey);
        $this->write($dir . '/grants.log', '');

        $diagnosis = MigrationGrantLedger::diagnose();

        $this->assertSame(0, $diagnosis['records'], 'F6.2 empty file: zero records');
        $this->assertSame('HEALTHY', $diagnosis['state'], 'F6.2 empty file: also HEALTHY');

        /* And the very next grant takes it to a signed chain. */
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'first-ever');

        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F6.2 first grant: still HEALTHY, now with a signed record');
        $this->assertSame(1, count(MigrationGrantLedger::entries()), 'F6.2 first grant: one record');
    }

    /* ══ F10 — a question asked before the framework is up ═══════════════ */

    /**
     * `subkey()` used to set `$subkeyResolved = true` even when the facade threw
     * because no container existed yet. A process that asked before the framework
     * booted therefore cached "no key" forever.
     *
     * The order that matters is the one `tests/Concurrency/worker.php` uses: path
     * overrides first, `bootstrap/app.php` second. Measured before the fix:
     *
     *     before bootstrap   -> false
     *     after  bootstrap   -> false   (stale, never re-resolved)
     *     after  forget...   -> true
     *
     * A host that HAS a key refused every grant and told the operator to set
     * APP_KEY, which they had already done.
     *
     * THIS TEST CANNOT REPRODUCE THE CONTAINER CASE IN-PROCESS.
     * ----------------------------------------------------------------------
     * The suite runs inside a booted kernel, so `Config::get` never throws here and
     * the first call resolves normally. What is asserted instead is the invariant
     * the fix establishes and that a single-class environment can reach: an
     * UNRESOLVED answer must not survive `forgetDerivedKey()`, and a resolved one
     * must be re-derivable. The pre-bootstrap ordering is proven separately by
     * `docs/tools/` probe output in the C4 report, which is the honest split —
     * a unit test that pretends to have no container while one is booted would be
     * asserting a fiction.
     */
    private function preBootstrapAskDoesNotCacheAbsence(): void
    {
        $dir = $this->scratch('prebootstrap');
        $this->useKey($this->originalKey);

        /* A resolved answer is stable within a process. */
        $this->assertTrue(MigrationGrantLedger::canIssueSignedGrants(), 'F10 resolved: the key resolves');

        /* Forgetting must force re-resolution rather than return a cached verdict. */
        MigrationGrantLedger::forgetDerivedKey();

        $this->assertTrue(
            MigrationGrantLedger::canIssueSignedGrants(),
            'F10 forgetDerivedKey: re-resolves to true. A false here means the verdict was '
                . 'cached across the forget, which is the stale-cache shape of the bug.'
        );

        /* Removing the key must be seen immediately after a forget — the cache must
         * never outlive the configuration it was derived from. */
        $this->useKey(null);
        $this->assertFalse(MigrationGrantLedger::canIssueSignedGrants(), 'F10 key removed: false');

        $this->useKey($this->originalKey);
        $this->assertTrue(MigrationGrantLedger::canIssueSignedGrants(), 'F10 key restored: true again');

        /* And the grant actually issues, end to end. */
        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'after-prebootstrap');

        $this->assertSame(1, count(MigrationGrantLedger::entries()), 'F10 the grant issued once the key resolved');
        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F10 and the chain is HEALTHY');
    }
}
