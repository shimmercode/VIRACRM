<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\LedgerIntegrityError;
use App\Support\Migrations\InstallationIdentity;
use App\Support\Migrations\MigrationGrantLedger;
use Tests\ViraTestCase;

/**
 * REGRESSION TESTS FOR THE C-4 CRITICAL REMEDIATION (F1–F4).
 *
 * Each case reproduces the EXACT attack the final security-closure audit proved,
 * against the state that attack needs — not a proxy for it. Every one of these
 * was measured as ACCEPTED before the fix and is refused after it.
 *
 *   F1  dangling symlink as the v2 marker, then a v2→v1 downgrade
 *       before: ACCEPTED  → after: refused
 *   F2  delete the spending record, keep a decoy, rewrite the anchor to `sig: 1`,
 *       then replay the same nonce
 *       before: ACCEPTED, nonce spent twice  → after: refused
 *   F3  diagnose on a broken MAC / a torn write / a forged record
 *       before: `ok`, exit 0, "Nothing to repair"  → after: MAC_INVALID exit 6,
 *               CHAIN_INVALID exit 8, and no exit 0 for damage
 *   F4  rebuild the anchor without `mac` (or edit `count` and keep the old mac)
 *       before: ACCEPTED, and the code re-signed it  → after: refused
 *
 * WHAT IS NOT COVERED, AND WHY
 * ----------------------------
 *   - POSIX ownership (`chown`/`fileowner`), native PHP CLI, MySQL/MariaDB and
 *     fsync are BLOCKED: there is no POSIX identity under php-wasm, `chown()`
 *     returns true and changes nothing (measured), and the umask is ignored.
 *     These are recorded as BLOCKED, never as PASS.
 *   - the `is_link` → `fopen` TOCTOU cannot be closed from PHP userland (no
 *     `O_NOFOLLOW`); the directory mode is the mitigation and it is documented.
 *   - two-process replay is exercised in `tests/Concurrency/run.mjs`.
 */
final class C4CriticalRemediationTest extends ViraTestCase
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
        \Tests\support\DatabaseHarness::bootApplication('crit');

        $this->dir = sys_get_temp_dir() . '/c4-crit-' . bin2hex(random_bytes(6));
        @mkdir($this->dir, 0700, true);

        try {
            $this->f1MarkerIsWitnessNotIsFile();
            $this->f1MarkerStateMatrix();
            $this->f1MarkerReplacedBetweenCheckAndUse();
            $this->f2ReplayAfterDeletionAndSigReset();
            $this->f2V1AfterV2IsRefused();
            $this->f2GrantConsumedExactlyOnce();
            $this->f3DiagnoseStatesAndExitCodes();
            $this->f3DiagnoseNeverExitsZeroOnDamage();
            $this->f3RecoveryCannotLaunderDamage();
            $this->f4AnchorMacOnEveryField();
            $this->f4AnchorFromAnotherInstallation();
            $this->f4MissingKeyAndRotation();
            $this->f4LegacyAnchorUpgradesOnce();
            $this->f4CrashBetweenAppendAndAnchor();
        } finally {
            $this->removeTree($this->dir);
        }
    }

    /* ══ fixtures ═════════════════════════════════════════════════════════ */

    private function fresh(string $tag): string
    {
        $dir = $this->dir . '/' . $tag;
        @mkdir($dir, 0700, true);

        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
        MigrationGrantLedger::forgetDerivedKey();

        return $dir;
    }

    private function spawn(string $tag, int $records): string
    {
        $dir = $this->fresh($tag);

        for ($i = 1; $i <= $records; $i++) {
            MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-' . $i);
        }

        return $dir;
    }

    /** The record field that carries the signature, whichever version wrote it. */
    private function signatureOf(array $row): string
    {
        return (string) ($row['hmac'] ?? $row['hash'] ?? '');
    }

    /** Canonical bytes, matching the class: sorted keys, no signature fields. */
    private function canonical(array $row): string
    {
        unset($row['hash'], $row['hmac']);
        ksort($row);

        return (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($path, $content);

        /* `file_put_contents` creates 0666 under this runtime, which the read-path
         * guard refuses — correctly. A fixture that forgot this would measure the
         * permission guard instead of the tamper it is setting up. */
        @chmod($path, 0600);
        clearstatcache(true, $path);
    }

    private function read(string $path): string
    {
        return (string) @file_get_contents($path);
    }

    private function lines(string $path): array
    {
        return array_values(array_filter(
            explode("\n", $this->read($path)),
            static fn (string $line): bool => trim($line) !== ''
        ));
    }

    private function assertRefused(string $label): void
    {
        $threw = null;

        try {
            MigrationGrantLedger::entries();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof LedgerIntegrityError,
            "{$label}: the ledger must be refused as tampered. Got: "
                . ($threw === null ? 'NO EXCEPTION' : $threw::class . ': ' . $threw->getMessage())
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

            if (is_dir($full) && ! is_link($full)) {
                $this->removeTree($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($path);
    }

    /* ══ F1 — the marker is a witness, not an `is_file()` ════════════════ */

    /**
     * THE PROVED ATTACK: replace the marker with a DANGLING SYMLINK.
     *
     * `is_file()` follows links, so it returned false and the host looked like one
     * that had never written v2. The downgrade then passed. Measured before:
     * ACCEPTED.
     */
    private function f1MarkerIsWitnessNotIsFile(): void
    {
        $dir = $this->spawn('f1a', 1);

        $this->assertTrue(
            is_file($dir . '/migration-grants.v2'),
            'F1 the host has written a v2 marker to begin with'
        );

        /* The attack, step for step as the audit ran it. */
        @unlink($dir . '/migration-grants.v2');
        symlink($this->dir . '/nowhere-at-all', $dir . '/migration-grants.v2');

        clearstatcache();
        $this->assertTrue(
            is_link($dir . '/migration-grants.v2'),
            'F1 the marker really is a symlink now'
        );
        $this->assertFalse(
            is_file($dir . '/migration-grants.v2'),
            'F1 and `is_file` really does report false — the reason the old guard missed it'
        );

        $row = json_decode($this->lines($dir . '/grants.log')[0], true);
        unset($row['v'], $row['hmac']);
        $row['hash'] = hash('sha256', $this->canonical($row));

        $this->write($dir . '/grants.log', json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");
        $this->write($dir . '/anchor.json', (string) json_encode([
            'count' => 1,
            'head' => $row['hash'],
            'ts' => gmdate('c'),
        ]));

        $this->assertRefused('F1 a dangling symlink as the marker must not re-open the downgrade');
    }

    /**
     * The state matrix the mission requires. Every row is an assertion, including
     * the ones that must be ACCEPTED: a guard that refuses everything is not a
     * guard, it is an outage.
     */
    private function f1MarkerStateMatrix(): void
    {
        /* marker absent + ledger v1 → legacy, accepted (compatibility policy). */
        $dir = $this->dir . '/f1m-absent-v1';
        @mkdir($dir, 0700, true);
        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
        MigrationGrantLedger::forgetDerivedKey();

        $genesis = str_repeat('0', 64);
        $prev = $genesis;
        $legacy = null;

        for ($i = 1; $i <= 2; $i++) {
            $r = [
                'seq' => $i, 'key' => 'token:up:l' . $i, 'token' => 'token',
                'direction' => 'up', 'nonce' => 'l' . $i, 'event' => 'grant_consumed',
                'pid' => 1, 'ts' => '2026-12-01T00:00:0' . $i . '+00:00', 'prev' => $prev,
            ];
            $r['hash'] = hash('sha256', $this->canonical($r));
            $prev = $r['hash'];
            $legacy[] = json_encode($r, JSON_UNESCAPED_SLASHES);
        }

        $this->write($dir . '/grants.log', implode("\n", $legacy) . "\n");
        $this->write($dir . '/anchor.json', (string) json_encode(['count' => 2, 'head' => $prev, 'ts' => 't']));

        $this->assertSame(2, count(MigrationGrantLedger::entries()), 'F1 matrix: absent marker + v1 ledger stays readable');
        $this->assertSame('LEGACY_UNVERIFIED', MigrationGrantLedger::diagnose()['state'], 'F1 matrix: and is labelled LEGACY_UNVERIFIED, not HEALTHY');

        /* marker absent + ledger v2 → impossible on an honest host. */
        $dir = $this->spawn('f1m-absent-v2', 2);
        @unlink($dir . '/migration-grants.v2');

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'F1 matrix: absent marker + v2 ledger verifies THROUGH THE MAC and the anchor; the marker is not the only check'
        );
        $this->assertSame(
            'HEALTHY',
            MigrationGrantLedger::diagnose()['state'],
            'F1 matrix: and diagnoses HEALTHY, because the chain itself still verifies'
        );

        /* marker healthy + ledger v1 → refused (this is the replay). */
        $dir = $this->spawn('f1m-ok-v1', 1);
        $row = json_decode($this->lines($dir . '/grants.log')[0], true);
        unset($row['v'], $row['hmac']);
        $row['hash'] = hash('sha256', $this->canonical($row));
        $this->write($dir . '/grants.log', json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");
        $this->write($dir . '/anchor.json', (string) json_encode(['count' => 1, 'head' => $row['hash'], 'ts' => 't', 'sig' => 1]));

        $this->assertRefused('F1 matrix: healthy marker + v1 ledger must be refused');

        /* marker healthy + ledger v2 → HEALTHY. */
        $dir = $this->spawn('f1m-ok-v2', 2);
        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F1 matrix: healthy marker + v2 ledger is HEALTHY');

        /* marker symlink to an EXISTING file → refused, not "present". */
        $dir = $this->spawn('f1m-link-file', 1);
        @unlink($dir . '/migration-grants.v2');
        $target = $this->dir . '/marker-target';
        $this->write($target, "v2\n");
        symlink($target, $dir . '/migration-grants.v2');

        $this->assertRefused('F1 matrix: a marker that is a symlink to a real file must still be refused');

        /* marker is a DIRECTORY → refused. */
        $dir = $this->spawn('f1m-dir', 1);
        @unlink($dir . '/migration-grants.v2');
        mkdir($dir . '/migration-grants.v2', 0700, true);

        $this->assertRefused('F1 matrix: a marker that is a directory must be refused');

        /* marker EMPTY → refused. */
        $dir = $this->spawn('f1m-empty', 1);
        $this->write($dir . '/migration-grants.v2', '');

        $this->assertRefused('F1 matrix: an empty marker must be refused, not read as "no marker"');

        /* marker CORRUPT → refused. */
        $dir = $this->spawn('f1m-corrupt', 1);
        $this->write($dir . '/migration-grants.v2', "not json and not v2\n");

        $this->assertRefused('F1 matrix: a corrupt marker must be refused');

        /* marker LEGACY (the pre-remediation `v2` file) → accepted and upgraded. */
        $dir = $this->spawn('f1m-legacy', 1);
        $this->write($dir . '/migration-grants.v2', "v2\n");

        $this->assertSame(
            1,
            count(MigrationGrantLedger::entries()),
            'F1 matrix: a legacy `v2` marker is migration-compatible'
        );

        $upgraded = json_decode($this->read($dir . '/migration-grants.v2'), true);
        $this->assertTrue(
            is_array($upgraded) && isset($upgraded['mac']),
            'F1 matrix: and is upgraded in place to the signed format on first read'
        );
    }

    /**
     * A marker swapped between the check and the use. This is the TOCTOU window,
     * and it CANNOT be closed from PHP userland — but a marker that was swapped
     * for a symlink before the read must still be caught, and it is.
     */
    private function f1MarkerReplacedBetweenCheckAndUse(): void
    {
        $dir = $this->spawn('f1r', 2);

        /* Read once, so any caching would be primed. */
        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F1 race: baseline is healthy');

        /* Swap it under the reader. */
        @unlink($dir . '/migration-grants.v2');
        symlink($this->dir . '/gone', $dir . '/migration-grants.v2');

        $this->assertRefused('F1 race: a marker swapped for a dangling link between two reads is caught');

        /* And back to a real file: the reader must recover, not latch. */
        @unlink($dir . '/migration-grants.v2');
        $this->write($dir . '/migration-grants.v2', "v2\n");

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'F1 race: restoring a valid marker restores readability'
        );
    }

    /* ══ F2 — the replay the audit proved ════════════════════════════════ */

    /**
     * THE PROVED ATTACK, reproduced step for step:
     *
     *   1. spend a grant with NONCE-2;
     *   2. spend a second, unrelated grant so the ledger stays non-empty;
     *   3. delete the record that spent NONCE-2;
     *   4. rewrite the survivor as seq 1 with a plain v1 hash;
     *   5. write an anchor that agrees: count 1, sig 1;
     *   6. spend NONCE-2 again.
     *
     * Before: ACCEPTED at step 5 and the nonce was spent twice at step 6.
     */
    private function f2ReplayAfterDeletionAndSigReset(): void
    {
        $dir = $this->fresh('f2');
        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');

        MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'NONCE-2');
        MigrationGrantLedger::consumeOnce('other_token', 'up', 'decoy');

        $this->assertTrue(
            is_file($dir . '/migration-grants.v2'),
            'F2 the host is genuinely a v2 host before the attack'
        );

        /* Keep only the decoy, rebuilt as the first record, unsigned. */
        $lines = $this->lines($dir . '/grants.log');
        $decoy = json_decode($lines[1], true);
        $decoy['seq'] = 1;
        $decoy['prev'] = str_repeat('0', 64);
        unset($decoy['v'], $decoy['hmac']);
        $decoy['hash'] = hash('sha256', $this->canonical($decoy));

        $this->write($dir . '/grants.log', json_encode($decoy, JSON_UNESCAPED_SLASHES) . "\n");
        $this->write($dir . '/anchor.json', (string) json_encode([
            'count' => 1,
            'head' => $decoy['hash'],
            'ts' => gmdate('c'),
            'sig' => 1,
        ]));

        /* Step 5: the read must refuse. */
        $this->assertRefused('F2 deleting the spending record and resetting sig to 1 must not verify');

        /* Step 6: and the nonce must not be spendable again. */
        $spentAgain = false;

        try {
            MigrationGrantLedger::consumeOnce('customer_phones', 'up', 'NONCE-2');
            $spentAgain = true;
        } catch (\Throwable) {
            /* Refused — which is the answer we want. */
        }

        $this->assertFalse($spentAgain, 'F2 the spent nonce must not be spendable a second time');
    }

    /** A v1 record after a v2 record is refused wherever it appears. */
    private function f2V1AfterV2IsRefused(): void
    {
        $dir = $this->spawn('f2b', 2);

        /* Inject a v1 record at the END, chained correctly. */
        $lines = $this->lines($dir . '/grants.log');
        $last = json_decode($lines[count($lines) - 1], true);

        $injected = [
            'seq' => 3, 'key' => 'token:up:injected', 'token' => 'token',
            'direction' => 'up', 'nonce' => 'injected', 'event' => 'grant_consumed',
            'pid' => 1, 'ts' => gmdate('c'), 'prev' => $this->signatureOf($last),
        ];
        $injected['hash'] = hash('sha256', $this->canonical($injected));

        $this->write($dir . '/grants.log', implode("\n", $lines) . "\n" . json_encode($injected, JSON_UNESCAPED_SLASHES) . "\n");

        $this->assertRefused('F2 a v1 record appended after a v2 record must be refused');
    }

    /** Exactly one consumption, and the second attempt is refused. */
    private function f2GrantConsumedExactlyOnce(): void
    {
        $dir = $this->spawn('f2c', 1);

        $spentAgain = false;

        try {
            MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-1');
            $spentAgain = true;
        } catch (BlockedMigrationException) {
            /* expected */
        }

        $this->assertFalse($spentAgain, 'F2 the same nonce is single-shot');

        $this->assertSame(1, count(MigrationGrantLedger::entries()), 'F2 and no second record was written');
        $this->assertTrue(MigrationGrantLedger::has('token', 'up', 'nonce-1'), 'F2 the grant is recorded');
        $this->assertFalse(MigrationGrantLedger::has('token', 'down', 'nonce-1'), 'F2 direction is part of the key');
    }

    /* ══ F3 — diagnose states and exit codes ═════════════════════════════ */

    private function f3DiagnoseStatesAndExitCodes(): void
    {
        /* HEALTHY */
        $dir = $this->spawn('f3a', 2);
        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('HEALTHY', $d['state'], 'F3 a verified chain is HEALTHY');
        $this->assertSame(0, $d['exit'], 'F3 HEALTHY exits 0');

        /* MAC_INVALID */
        $dir = $this->spawn('f3b', 2);
        $lines = $this->lines($dir . '/grants.log');
        $row = json_decode($lines[1], true);
        $row['nonce'] = 'forged';
        $this->write($dir . '/grants.log', $lines[0] . "\n" . json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");

        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('MAC_INVALID', $d['state'], 'F3 a broken MAC is MAC_INVALID, not ok');
        $this->assertSame(6, $d['exit'], 'F3 MAC_INVALID exits 6');

        /* CHAIN_INVALID, torn write */
        $dir = $this->spawn('f3c', 2);
        $this->write($dir . '/grants.log', $this->read($dir . '/grants.log') . '{"seq":3,"key":"to');

        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('CHAIN_INVALID', $d['state'], 'F3 a torn write is CHAIN_INVALID');
        $this->assertSame(8, $d['exit'], 'F3 a torn write exits 8');
        $this->assertTrue(
            str_contains($d['detail'], 'interrupted') || str_contains($d['detail'], 'partial'),
            'F3 and the message names an interrupted append, not a deleted record'
        );

        /* ANCHOR_AHEAD */
        $dir = $this->spawn('f3d', 2);
        $lines = $this->lines($dir . '/grants.log');
        $this->write($dir . '/grants.log', $lines[0] . "\n");

        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('ANCHOR_AHEAD', $d['state'], 'F3 a removed record is ANCHOR_AHEAD');
        $this->assertSame(3, $d['exit'], 'F3 ANCHOR_AHEAD exits 3');

        /* LEDGER_AHEAD */
        $dir = $this->spawn('f3e', 3);
        MigrationGrantLedger::simulateInterruptedAnchorForTests(2);

        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('LEDGER_AHEAD', $d['state'], 'F3 an interrupted anchor write is LEDGER_AHEAD');
        $this->assertSame(2, $d['exit'], 'F3 LEDGER_AHEAD exits 2');

        /* MARKER_INVALID */
        $dir = $this->spawn('f3f', 2);
        @unlink($dir . '/migration-grants.v2');
        symlink($this->dir . '/absent', $dir . '/migration-grants.v2');

        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('MARKER_INVALID', $d['state'], 'F3 a dangling marker is MARKER_INVALID');
        $this->assertSame(7, $d['exit'], 'F3 MARKER_INVALID exits 7');

        /* ANCHOR_INVALID */
        $dir = $this->spawn('f3g', 2);
        $anchor = json_decode($this->read($dir . '/anchor.json'), true);
        $anchor['count'] = 1;
        $this->write($dir . '/anchor.json', (string) json_encode($anchor));

        $d = MigrationGrantLedger::diagnose();
        $this->assertSame('ANCHOR_INVALID', $d['state'], 'F3 an edited anchor is ANCHOR_INVALID');
        $this->assertSame(9, $d['exit'], 'F3 ANCHOR_INVALID exits 9');
    }

    /** No damaged state may exit 0 — the defect the audit found. */
    private function f3DiagnoseNeverExitsZeroOnDamage(): void
    {
        $brokenMac = $this->spawn('f3z1', 2);
        $lines = $this->lines($brokenMac . '/grants.log');
        $row = json_decode($lines[1], true);
        $row['nonce'] = 'x';
        $this->write($brokenMac . '/grants.log', $lines[0] . "\n" . json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");

        $torn = $this->spawn('f3z2', 2);
        $this->write($torn . '/grants.log', $this->read($torn . '/grants.log') . '{"seq":3');

        foreach ([$brokenMac => 'MAC damage', $torn => 'a torn write'] as $dir => $label) {
            MigrationGrantLedger::usePath($dir . '/grants.log');
            MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
            MigrationGrantLedger::forgetDerivedKey();

            $d = MigrationGrantLedger::diagnose();

            $this->assertTrue(
                $d['exit'] !== 0,
                "F3 {$label} must never exit 0 (got state {$d['state']}, exit {$d['exit']})"
            );
        }
    }

    /** Repair must not convert damage into a healthy, signed anchor. */
    private function f3RecoveryCannotLaunderDamage(): void
    {
        $dir = $this->spawn('f3r', 2);

        /* Order matters: pull the anchor back FIRST, while the chain is still sound
         * (the simulation verifies the chain it is describing). Then damage the
         * record the anchor does not cover, so the files are shaped like a
         * repairable "ledger ahead" — the state repair is allowed to act on. If
         * repair runs anyway, the forged record is laundered into a signed anchor. */
        MigrationGrantLedger::simulateInterruptedAnchorForTests(1);

        $lines = $this->lines($dir . '/grants.log');
        $row = json_decode($lines[1], true);
        $row['nonce'] = 'forged';
        $this->write($dir . '/grants.log', $lines[0] . "\n" . json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");

        $threw = null;

        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof LedgerIntegrityError,
            'F3 repair must refuse to launder a forged record. Got: '
                . ($threw === null ? 'IT REPAIRED THE DAMAGE' : $threw::class)
        );

        $this->assertSame(
            0,
            MigrationGrantLedger::diagnose()['exit'] === 0 ? 1 : 0,
            'F3 the failure is classified, not reported as nothing to do'
        );
    }

    /* ══ F4 — the anchor is authenticated ════════════════════════════════ */

    private function f4AnchorMacOnEveryField(): void
    {
        /* Editing any covered field invalidates the MAC. */
        foreach (['count' => 1, 'sig' => 1, 'head' => str_repeat('a', 64)] as $field => $value) {
            $dir = $this->spawn('f4-' . $field, 2);
            $anchor = json_decode($this->read($dir . '/anchor.json'), true);

            $this->assertTrue(
                isset($anchor['mac']),
                "F4 the anchor carries a MAC for field {$field}"
            );

            $anchor[$field] = $value;
            $this->write($dir . '/anchor.json', (string) json_encode($anchor));

            $this->assertRefused("F4 editing the anchor's {$field} must invalidate the MAC");
        }

        /* Deleting the MAC is not "an unsigned legacy anchor": the format marker
         * is still there, and it says this anchor should be signed. */
        $dir = $this->spawn('f4-nomac', 2);
        $anchor = json_decode($this->read($dir . '/anchor.json'), true);
        unset($anchor['mac']);
        $this->write($dir . '/anchor.json', (string) json_encode($anchor));

        $this->assertRefused('F4 an anchor with fmt but no mac must be refused');

        /* Stripping fmt AND mac — the "make it look pre-remediation" trick, which
         * the first version of this fix would have re-signed for the attacker. */
        $dir = $this->spawn('f4-stripped', 2);
        $anchor = json_decode($this->read($dir . '/anchor.json'), true);
        unset($anchor['mac'], $anchor['fmt'], $anchor['inst']);
        $this->write($dir . '/anchor.json', (string) json_encode($anchor));

        $this->assertRefused('F4 stripping fmt+mac on a host with a v2 marker must not be re-signed');
    }

    /**
     * AN ANCHOR FROM ANOTHER INSTALLATION — WHAT IS AND IS NOT DEFENDED.
     *
     * `inst` is derived from `base_path()` plus the APP_KEY, so it distinguishes
     * installations that differ in *deployment path* or in key. It does NOT
     * distinguish two installations that share both — which is the common
     * staging/production setup where the same code is deployed to the same path
     * under the same APP_KEY.
     *
     * This test asserts the defended half. The undefended half is asserted too,
     * because a test that only covered the working half would leave the gap
     * invisible — and the gap is recorded as OD-C4-12 for an owner decision.
     */
    private function f4AnchorFromAnotherInstallation(): void
    {
        /* HOST A WRITES UNDER A REAL IDENTITY FIRST. Without this the anchor it
         * produces is a LEGACY anchor (no `kid`), and a legacy anchor is
         * deliberately still accepted on a host that has an identity — otherwise
         * every existing installation would break on upgrade. Testing the
         * transplant with a legacy anchor would therefore prove nothing about F8.
         * The identity is what puts `kid` in the payload, and `kid` is what makes
         * the "shared key, shared path" transplant visible. */
        $dirA = $this->dir . '/f8-host-a';
        @mkdir($dirA, 0700, true);
        InstallationIdentity::useDirectory($dirA);
        InstallationIdentity::generate($dirA);
        MigrationGrantLedger::forgetDerivedKey();

        $a = $this->spawn('f4-inst-a', 2);
        $b = $this->spawn('f4-inst-b', 2);

        $anchorA = $this->read($a . '/anchor.json');
        $parsedA = json_decode($anchorA, true);

        $this->assertTrue(
            isset($parsedA['kid']) && $parsedA['kid'] !== '',
            'F8 an anchor written on a host WITH an identity carries a kid'
        );
        $this->assertSame(
            InstallationIdentity::load()?->id(),
            $parsedA['inst'] ?? null,
            'F8 and its inst is the installation id, not a function of APP_KEY'
        );
        $this->assertSame(
            InstallationIdentity::load()?->keyId(),
            $parsedA['kid'] ?? null,
            'F8 and its kid names the installation key'
        );

        /* ── the DEFENDED half: a different installation identity ────────── */
        MigrationGrantLedger::usePath($b . '/grants.log');
        MigrationGrantLedger::useAnchorPath($b . '/anchor.json');
        MigrationGrantLedger::forgetDerivedKey();

        /* Simulate an installation that is genuinely elsewhere. */
        MigrationGrantLedger::overrideInstallationIdForTests(str_repeat('9', 64));

        $this->write($b . '/anchor.json', $anchorA);

        $threw = null;

        try {
            MigrationGrantLedger::entries();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof LedgerIntegrityError,
            'F4 an anchor carrying a valid MAC but a different installation id must be refused. Got: '
                . ($threw === null ? 'ACCEPTED' : $threw::class)
        );

        /* ══ THE FORMERLY-UNDEFENDED HALF — F8 CLOSED IT ═══════════════════
         *
         * This block used to assert the opposite: that with a shared APP_KEY and a
         * shared deployment path, the transplanted anchor VERIFIES, and that the
         * limit was recorded as OD-C4-12 rather than defended. That was honest and
         * it was the reason F8 stayed OPEN.
         *
         * With an installation identity the two hosts no longer share a signing
         * key even when they share everything else, so the same transplant is now
         * REFUSED. The assertion is inverted here rather than deleted, because
         * deleting it would lose the record of what was broken and let a future
         * refactor reintroduce it silently.
         */
        MigrationGrantLedger::overrideInstallationIdForTests(null);
        MigrationGrantLedger::forgetDerivedKey();

        /* Host B has its own identity — a different secret, hence a different
         * signing key, even though APP_KEY and base_path() are identical. */
        $dirB = $this->dir . '/f8-host-b';
        @mkdir($dirB, 0700, true);
        InstallationIdentity::useDirectory($dirB);
        InstallationIdentity::generate($dirB);
        MigrationGrantLedger::clearIdentityOverrideForTests(); /* re-read from disk */
        MigrationGrantLedger::forgetDerivedKey();

        $this->write($b . '/anchor.json', $anchorA);

        $threw2 = $this->assertRefusedReturns('F8 a transplanted anchor is REFUSED when both hosts have identities');

        $this->assertTrue(
            $threw2 instanceof LedgerIntegrityError,
            'F8 the refusal is an integrity error, not a crash. Got: ' . ($threw2 === null ? 'ACCEPTED' : $threw2::class)
        );

        InstallationIdentity::useDirectory(null);
        MigrationGrantLedger::clearIdentityOverrideForTests();
    }

    /** Like assertRefused, but hands back what was thrown so the test can check the type. */
    private function assertRefusedReturns(string $message): ?\Throwable
    {
        try {
            MigrationGrantLedger::entries();
        } catch (\Throwable $e) {
            return $e;
        }

        $this->assertTrue(false, $message . ': the call was ACCEPTED');

        return null;
    }

    private function f4MissingKeyAndRotation(): void
    {
        $dir = $this->spawn('f4-key', 2);
        $original = config('app.key');

        try {
            /* Key removed: a v2 anchor cannot be verified, so everything stops. */
            config(['app.key' => null]);
            MigrationGrantLedger::forgetDerivedKey();

            $this->assertRefused('F4 with APP_KEY removed, a signed anchor cannot be verified');

            /* Key rotated: the MAC no longer matches. */
            config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
            MigrationGrantLedger::forgetDerivedKey();

            $this->assertRefused('F4 with APP_KEY rotated, the old anchor no longer verifies');
        } finally {
            config(['app.key' => $original]);
            MigrationGrantLedger::forgetDerivedKey();
        }

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'F4 restoring the original key restores verification — proving the refusals were the key'
        );
    }

    /**
     * A genuine pre-remediation anchor (fmt, mac and inst all absent, NO marker)
     * is upgraded exactly once. This is the only path that accepts an unsigned
     * anchor, and it leaves a signed one behind.
     */
    private function f4LegacyAnchorUpgradesOnce(): void
    {
        $dir = $this->dir . '/f4-legacy';
        @mkdir($dir, 0700, true);
        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
        MigrationGrantLedger::forgetDerivedKey();

        $genesis = str_repeat('0', 64);
        $prev = $genesis;
        $lines = [];

        for ($i = 1; $i <= 2; $i++) {
            $r = [
                'seq' => $i, 'key' => 'token:up:u' . $i, 'token' => 'token',
                'direction' => 'up', 'nonce' => 'u' . $i, 'event' => 'grant_consumed',
                'pid' => 1, 'ts' => '2026-12-01T00:00:0' . $i . '+00:00', 'prev' => $prev,
            ];
            $r['hash'] = hash('sha256', $this->canonical($r));
            $prev = $r['hash'];
            $lines[] = json_encode($r, JSON_UNESCAPED_SLASHES);
        }

        $this->write($dir . '/grants.log', implode("\n", $lines) . "\n");

        /* NO ts field either: the pre-remediation anchor had one, but the point of
         * this fixture is the ABSENCE of fmt/mac/inst. */
        $this->write($dir . '/anchor.json', (string) json_encode(['count' => 2, 'head' => $prev]));

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'F4 a pre-remediation anchor over a legacy chain is readable'
        );

        $anchor = json_decode($this->read($dir . '/anchor.json'), true);

        $this->assertTrue(
            is_array($anchor) && isset($anchor['mac'], $anchor['fmt']),
            'F4 and is upgraded to a signed anchor on first read'
        );

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'F4 the upgraded anchor still verifies'
        );

        /*
         * THE LIMIT, ASSERTED RATHER THAN GLOSSED OVER.
         *
         * This chain is pure v1, so no marker was written (the marker means "this
         * host produced a key-signed RECORD", and it produced none). Stripping the
         * upgraded anchor's `fmt`/`mac` therefore lands back on the legacy branch and
         * the ledger stays readable. That is CORRECT for a v1 chain — refusing it
         * would make a genuine legacy install unreadable — but it does mean that on a
         * v1-only host the anchor is re-signable by anyone who can write it.
         *
         * The next append resolves it permanently: it produces a v2 record, which
         * writes the marker, after which a stripped anchor IS refused. Both halves
         * are asserted so the boundary is exact.
         */
        $stripped = json_decode($this->read($dir . '/anchor.json'), true);
        unset($stripped['mac'], $stripped['fmt'], $stripped['inst']);
        $this->write($dir . '/anchor.json', (string) json_encode($stripped));

        $this->assertSame(
            2,
            count(MigrationGrantLedger::entries()),
            'F4 on a v1-only host an unsigned anchor is re-signed rather than refused — the documented v1 limit'
        );

        /* The first signed append closes it for good. */
        MigrationGrantLedger::consumeOnce('token', 'up', 'nonce-upgrade');

        $this->assertTrue(
            is_file($dir . '/migration-grants.v2'),
            'F4 the first v2 append writes the marker'
        );

        $after = json_decode($this->read($dir . '/anchor.json'), true);
        unset($after['mac'], $after['fmt'], $after['inst']);
        $this->write($dir . '/anchor.json', (string) json_encode($after));

        $this->assertRefused('F4 once the host has signed a record, stripping the anchor is refused');
    }

    /**
     * The crash case: a record is appended and the anchor is not advanced. The
     * state is LEDGER_AHEAD, and only that state is repairable.
     */
    private function f4CrashBetweenAppendAndAnchor(): void
    {
        $dir = $this->spawn('f4-crash', 3);

        MigrationGrantLedger::simulateInterruptedAnchorForTests(2);

        $this->assertSame('LEDGER_AHEAD', MigrationGrantLedger::diagnose()['state'], 'F4 the crash state is LEDGER_AHEAD');
        $this->assertRefused('F4 and consumption is blocked until it is repaired');

        $result = MigrationGrantLedger::repairAnchorFromVerifiedLedger();

        $this->assertSame(2, $result['before'], 'F4 repair reports the stale count');
        $this->assertSame(3, $result['after'], 'F4 repair reports the verified count');

        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F4 and the state afterwards is HEALTHY');
        $this->assertSame(3, count(MigrationGrantLedger::entries()), 'F4 no record was lost by the repair');
    }
}
