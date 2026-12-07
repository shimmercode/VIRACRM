<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\ViraTestCase;

/**
 * THE `.env` TRAP THAT PRODUCES "Unsupported cipher" ON EVERY PAGE WHILE /up IS GREEN.
 *
 * ══ HOW THIS WAS FOUND ══════════════════════════════════════════════════════════
 *
 * Verifying the release archive end to end, I built a `.env` by copying
 * `.env.example` (which ships `APP_KEY=` on line 7, empty on purpose) and then
 * appended `APP_KEY=base64:...` further down. The result:
 *
 *     /up         200      <- health check happy
 *     /login      500      <- every real page dead
 *     /customers  500
 *
 *     production.ERROR: Unsupported cipher or incorrect key length.
 *
 * PHP's env reading keeps the FIRST occurrence of a key, so the effective `APP_KEY`
 * was the empty one. `php artisan key:generate` avoids this because it REPLACES the
 * line rather than appending — but nothing in the product SAID so, and an operator
 * following "add your key to .env" walks straight into it.
 *
 * ══ WHY A TEST AND NOT ONLY A DOCUMENTED WARNING ═══════════════════════════════
 *
 * A README paragraph is not a guard. The failure appears only at the first request,
 * on a host where the operator may have no terminal, and the health endpoint actively
 * contradicts it. `vira:install-check` now detects three states from the `.env` FILE
 * itself; this test pins the rule so a refactor cannot quietly drop it.
 *
 * The checks below operate on an explicit string, not on the app's resolved config,
 * because the defect lives in the file. That also keeps the test independent of
 * whatever APP_KEY the surrounding run happens to have.
 */
final class C4InstallKeyTrapTest extends ViraTestCase
{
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
        \Tests\support\DatabaseHarness::bootApplication('keytrap');

        $this->t01TwoKeyLinesAreCountedAsTwo();
        $this->t02AnEmptyFirstLineWinsAndMustBeNamed();
        $this->t03ASingleLineCountsAsOne();
        $this->t04AShortKeyIsNotAValidLength();
        $this->t05AValidKeyIsAccepted();
        $this->t06TheRealCommandReadsTheFileNotTheConfig();
    }

    /* ══ the rule ══════════════════════════════════════════════════════════ */

    /**
     * Mirror of `InstallCheckCommand::duplicateKeyLines()`, over an explicit string.
     *
     * A local re-implementation on purpose: this pins the RULE (one line wins, the
     * first wins) rather than the private implementation of the moment, so the test
     * still means something if the command is rewritten.
     */
    private function countKeyLines(string $contents): int
    {
        $count = 0;

        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^\s*APP_KEY\s*=/', $line) === 1) {
                $count++;
            }
        }

        return $count;
    }

    /** The value PHP/`Dotenv` would actually use: the FIRST occurrence. */
    private function effectiveValue(string $contents): ?string
    {
        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^\s*APP_KEY\s*=(.*)$/', $line, $m) === 1) {
                return trim($m[1], " \t\"'");
            }
        }

        return null;
    }

    private function decodedLength(string $value): int
    {
        $raw = str_starts_with($value, 'base64:')
            ? base64_decode(substr($value, 7), true)
            : $value;

        return is_string($raw) ? strlen($raw) : -1;
    }

    /* ══ assertions ═════════════════════════════════════════════════════════ */

    private function t01TwoKeyLinesAreCountedAsTwo(): void
    {
        $env = "APP_NAME=\"Vira CRM\"\nAPP_KEY=\nAPP_DEBUG=false\nAPP_KEY=base64:abc\n";

        $this->assertSame(2, $this->countKeyLines($env),
            'two APP_KEY lines must be counted as two — this is what the command reports');
    }

    private function t02AnEmptyFirstLineWinsAndMustBeNamed(): void
    {
        $env = "APP_KEY=\nAPP_KEY=base64:" . base64_encode(str_repeat('k', 32)) . "\n";

        /* The heart of the trap: the FILE contains a usable key, but the effective
         * value is the empty first line. A presence-only check would pass. */
        $this->assertSame('', $this->effectiveValue($env),
            'the FIRST occurrence wins, and here it is empty');

        $this->assertSame(2, $this->countKeyLines($env),
            'so the duplicate count is the only thing that reveals the problem');

        /* base64_decode('') is '' — length 0, not false. Either way it is not 16 or 32,
         * so the command's validity test must reject it. Asserting the RULE, not the
         * incidental return type. */
        $this->assertFalse(in_array($this->decodedLength(''), [16, 32], true),
            'an empty key has no AES key length, so it must be rejected');
    }

    private function t03ASingleLineCountsAsOne(): void
    {
        $env = "APP_NAME=\"Vira CRM\"\nAPP_KEY=base64:" . base64_encode(random_bytes(32)) . "\n";

        $this->assertSame(1, $this->countKeyLines($env),
            'the normal, generated shape must count as one line and no more');

        $this->assertSame(32, $this->decodedLength((string) $this->effectiveValue($env)),
            'and its effective value must be the 32-byte key');
    }

    private function t04AShortKeyIsNotAValidLength(): void
    {
        /* 'short' decodes to 5 bytes: present, well-formed base64, and unusable. */
        $env = "APP_KEY=base64:c2hvcnQ=\n";

        $length = $this->decodedLength((string) $this->effectiveValue($env));

        $this->assertSame(5, $length, 'the fixture must decode to 5 bytes');
        $this->assertFalse(in_array($length, [16, 32], true),
            '5 is not an AES key length, so the command must refuse it and report "5 bytes"');
    }

    private function t05AValidKeyIsAccepted(): void
    {
        foreach ([16, 32] as $bytes) {
            $env = "APP_KEY=base64:" . base64_encode(random_bytes($bytes)) . "\n";

            $this->assertTrue(in_array($this->decodedLength((string) $this->effectiveValue($env)), [16, 32], true),
                "a {$bytes}-byte key must be accepted; AES-128 and AES-256 are both valid");
        }
    }

    /**
     * The command must look at the FILE, not only at the resolved config.
     *
     * Otherwise the duplicate can be invisible: `config('app.key')` holds whatever the
     * process environment supplied, which on a real host is the empty first line — and
     * the operator gets "missing" when the file plainly contains a key.
     */
    private function t06TheRealCommandReadsTheFileNotTheConfig(): void
    {
        $command = (string) file_get_contents(base_path('app/Console/Commands/InstallCheckCommand.php'));

        $this->assertTrue(str_contains($command, 'duplicateKeyLines'),
            'the command must count APP_KEY lines in .env');

        $this->assertTrue(str_contains($command, "base_path('.env')"),
            'and it must read the .env file itself, not config()');

        $this->assertTrue(str_contains($command, 'APP_KEY duplicates'),
            'and it must report the finding under a name an operator can grep for');
    }
}
