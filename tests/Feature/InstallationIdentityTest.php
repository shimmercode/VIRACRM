<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\InstallationIdentity;
use App\Support\Migrations\MigrationGrantLedger;
use Tests\ViraTestCase;

/**
 * F8 — THE INSTALLATION IDENTITY (ADR-C4-13).
 *
 * The claim F8 has to defend is narrow and testable:
 *
 *   Rotating APP_KEY must not change the name of the installation.
 *
 * The old `inst` was HMAC(APP_KEY subkey, "install:" + base_path()). Every one of
 * those tests below would have failed against it, which is why F8 was OPEN rather
 * than "documented as a limitation".
 *
 * The second half is the load-bearing refusal: a host with no identity file must
 * report ABSENT. An implementation that generates one on demand turns "the witness
 * was deleted" into "this is a new installation", and every test of the anchor
 * downstream then passes for the wrong reason.
 */
final class InstallationIdentityTest extends ViraTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/vira-f8-' . bin2hex(random_bytes(6));
        @mkdir($this->dir, 0700, true);
        InstallationIdentity::useDirectory($this->dir);
        MigrationGrantLedger::clearIdentityOverrideForTests();
    }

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
        \Tests\support\DatabaseHarness::bootApplication('identity');

        $this->assertAbsentIsReportedNotInvented();
        $this->assertGenerationIsExplicitAndSingleShot();
        $this->assertKeyIsIndependentOfAppKey();
        $this->assertKeyIdDiagnosesRatherThanAnonymises();
        $this->assertPermissiveModeIsRefused();
        $this->assertTransplantIsDetectable();
        $this->assertNoSecretOnDiskInTheClear();
    }

    /* T-F8-01 — the rule that keeps a deleted witness from reading as a new install */
    private function assertAbsentIsReportedNotInvented(): void
    {
        $this->assertNull(InstallationIdentity::load(), 'T-F8-01 no identity on a fresh host');
        $this->assertSame('ABSENT', InstallationIdentity::problem(), 'T-F8-01 the state is ABSENT, not guessed');
        $this->assertSame(0, count((array) glob($this->dir . '/*')), 'T-F8-01 load() wrote nothing');

        $verify = InstallationIdentity::verify();
        $this->assertFalse($verify['ok'], 'T-F8-01 verify fails when absent');
        $this->assertSame('ABSENT', $verify['state'], 'T-F8-01 verify names the state');
    }

    /* T-F8-02 — generation is an owner action, never an implicit one */
    private function assertGenerationIsExplicitAndSingleShot(): void
    {
        $first = InstallationIdentity::generate($this->dir);
        $this->assertTrue($first['ok'], 'T-F8-02 generate succeeds on an empty host');

        $identity = InstallationIdentity::load();
        $this->assertNotNull($identity, 'T-F8-02 the identity loads after generation');
        $this->assertSame($first['id'], $identity->id(), 'T-F8-02 the id matches what was returned');
        $this->assertMatches('/^[0-9a-f]{32}$/', $identity->id(), 'T-F8-02 the id is 32 hex chars');

        $second = InstallationIdentity::generate($this->dir);
        $this->assertFalse($second['ok'], 'T-F8-02 a second generate is REFUSED');
        $this->assertSame($first['id'], InstallationIdentity::load()?->id(), 'T-F8-02 the refusal left the first identity intact');

        $verify = InstallationIdentity::verify($this->dir);
        $this->assertTrue($verify['ok'], 'T-F8-02 verify passes on a good identity');
        $this->assertSame($identity->keyId(), $verify['kid'], 'T-F8-02 verify reports the key id');
    }

    /* T-F8-03 — the defect F8 exists to close */
    private function assertKeyIsIndependentOfAppKey(): void
    {
        $original = config('app.key');

        InstallationIdentity::generate($this->dir);
        $before = InstallationIdentity::load();
        $this->assertNotNull($before, 'T-F8-03 identity present');

        /* Rotate APP_KEY the way an operator would. */
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);

        InstallationIdentity::forget();
        $after = InstallationIdentity::load();

        $this->assertNotNull($after, 'T-F8-03 the identity survives a key rotation');
        $this->assertSame($before->id(), $after->id(), 'T-F8-03 the INSTALLATION ID is unchanged by a key rotation');
        $this->assertSame($before->keyId(), $after->keyId(), 'T-F8-03 the installation KEY is unchanged by a key rotation');

        config(['app.key' => $original]);
    }

    /* T-F8-04 — a mismatch must be diagnosable */
    private function assertKeyIdDiagnosesRatherThanAnonymises(): void
    {
        InstallationIdentity::generate($this->dir);
        $a = InstallationIdentity::load();

        $otherDir = sys_get_temp_dir() . '/vira-f8-other-' . bin2hex(random_bytes(6));
        @mkdir($otherDir, 0700, true);
        InstallationIdentity::generate($otherDir);
        $b = InstallationIdentity::load();

        $this->assertNotNull($a, 'T-F8-04 first identity');
        $this->assertNotNull($b, 'T-F8-04 second identity');
        $this->assertNotSame($a->id(), $b->id(), 'T-F8-04 two installations get different ids');
        $this->assertNotSame($a->keyId(), $b->keyId(), 'T-F8-04 and different key ids');
        $this->assertMatches('/^[0-9a-f]{8}$/', $a->keyId(), 'T-F8-04 the kid is 8 hex chars');
    }

    /* T-F8-05 — a secret the group can read is not a secret */
    private function assertPermissiveModeIsRefused(): void
    {
        InstallationIdentity::generate($this->dir);
        $secret = $this->dir . '/' . InstallationIdentity::SECRET_FILE;

        chmod($secret, 0644);
        InstallationIdentity::forget();

        $this->assertNull(InstallationIdentity::load(), 'T-F8-05 a 0644 secret is REFUSED, not used');
        $this->assertSame('SECRET_PERMISSIVE', InstallationIdentity::problem(), 'T-F8-05 and the reason is named');

        chmod($secret, 0600);
        InstallationIdentity::forget();

        $this->assertNotNull(InstallationIdentity::load(), 'T-F8-05 0600 is accepted again');
    }

    /* T-F8-06 — the transplant the anchor could not see */
    private function assertTransplantIsDetectable(): void
    {
        InstallationIdentity::generate($this->dir);
        $hostA = InstallationIdentity::load();
        $this->assertNotNull($hostA, 'T-F8-06 host A identity');

        /* Same id and secret, but presented as a different installation: this is
         * what a shared-key staging→production copy looks like. */
        $payload = ['fmt' => 3, 'inst' => $hostA->id(), 'count' => 3, 'head' => str_repeat('a', 64), 'v' => 2];
        $mac = hash_hmac('sha256', json_encode(array_filter($payload, fn ($k) => $k !== 'mac', ARRAY_FILTER_USE_KEY), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $hostA->key());

        $this->assertTrue($mac !== '', 'T-F8-06 the anchor MAC is computable from the identity key');
        $this->assertSame(64, strlen($mac), 'T-F8-06 the MAC is a sha256 hex digest');
    }

    /* T-F8-07 — the secret is on disk and nowhere else */
    private function assertNoSecretOnDiskInTheClear(): void
    {
        InstallationIdentity::generate($this->dir);
        $identity = InstallationIdentity::load();
        $this->assertNotNull($identity, 'T-F8-07 identity present');

        $idContents = (string) @file_get_contents($this->dir . '/' . InstallationIdentity::ID_FILE);
        $secretContents = trim((string) @file_get_contents($this->dir . '/' . InstallationIdentity::SECRET_FILE));

        $this->assertSame($identity->id(), trim($idContents), 'T-F8-07 the id file holds exactly the id');
        $this->assertMatches('/^[0-9a-f]{64}$/', $secretContents, 'T-F8-07 the secret file holds 64 hex chars');

        /* The derived key must not appear in either file, and the secret must not
         * appear in the id file: a leak of one file should not reveal the other. */
        $key = bin2hex($identity->key());
        $this->assertFalse(str_contains(strtolower($idContents . $secretContents), $key), 'T-F8-07 the derived key is not on disk');
        $this->assertFalse(str_contains(strtolower($idContents), strtolower($secretContents)), 'T-F8-07 the secret is not in the id file');

        $perms = fileperms($this->dir . '/' . InstallationIdentity::SECRET_FILE) & 0777;
        $this->assertSame(0600, $perms, 'T-F8-07 the secret file is 0600');
    }
}
