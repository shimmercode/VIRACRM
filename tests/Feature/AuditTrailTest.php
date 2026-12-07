<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use App\Services\Security\AuditRecorder;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-10.04 — the audit trail records the events §10 names, and never the secret.
 *
 * ══ WHAT WAS ALREADY TESTED, AND WHAT WAS NOT ═══════════════════════════════
 *
 * `Unit/AuditRedactionTest` proves `AuditLog::redact()` masks forbidden keys. That
 * is a real test of a real function, and it is not the requirement. §10 asks that
 * create, edit, delete, password-reveal and confidential-export be *recorded*, and
 * the redactor is only the last line of defence inside that.
 *
 * Nothing asserted that an event reaches the table. `AuditRecorder::record()` could
 * have returned null for every call — its own docblock makes a point of swallowing
 * errors so a full audit table never blocks an accountant — and both the redaction
 * unit test and the schema test would still pass. A recorder that fails silently is
 * exactly the shape of bug that needs an assertion rather than a reader.
 *
 * ══ WHAT THIS ASSERTS, AND WHY EACH ONE IS HERE ═════════════════════════════
 *
 *   T-AUD-01  a recorded event lands in audit_logs with its actor, subject and IP
 *   T-AUD-02  the five event kinds §10 names are all accepted and distinguishable
 *   T-AUD-03  a change set containing a password never stores the password
 *   T-AUD-04  a description containing a secret value is scrubbed, not dropped
 *   T-AUD-05  a write failure does not propagate into the caller's action
 *
 * T-AUD-05 is the one that makes T-AUD-01 meaningful. If the recorder swallowed
 * failures *and* this suite only checked the happy path, "audit works" would mean
 * "audit works when nothing goes wrong", which is when it does not matter.
 */
final class AuditTrailTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    protected function setUp(): void
    {
        $this->harness = DatabaseHarness::boot('audit-trail')->migrate();
    }

    protected function tearDown(): void
    {
        $this->harness->destroy();
    }

    public function run(): void
    {
        $this->assertARecordedEventIsStoredWithItsActor();
        $this->assertEveryEventKindIsAccepted();
        $this->assertASecretInAChangeSetIsNeverStored();
        $this->assertASecretInADescriptionIsScrubbedNotDropped();
        $this->assertAFailedWriteDoesNotBreakTheCaller();
    }

    private function makeUser(string $email): User
    {
        return User::query()->create([
            'name' => 'کاربر آزمون',
            'username' => 'audit-' . substr(md5($email), 0, 8),
            'email' => $email,
            'password' => password_hash('Secret#123456', PASSWORD_BCRYPT),
            'is_active' => true,
        ]);
    }

    /* T-AUD-01 */
    private function assertARecordedEventIsStoredWithItsActor(): void
    {
        $user = $this->makeUser('audit-actor@example.test');

        $customer = Customer::query()->create([
            'type' => \App\Enums\CustomerType::Natural,
            'first_name' => 'سارا',
            'last_name' => 'احمدی',
            'display_name' => 'سارا احمدی',
            'status' => 'active',
        ]);

        $before = AuditLog::query()->count();

        $row = AuditRecorder::record(
            AuditRecorder::CREATED,
            $customer,
            'ایجاد پروندهٔ مشتری',
            ['display_name' => 'سارا احمدی'],
            $user->id
        );

        $this->assertNotNull($row, 'T-AUD-01 the recorder returns the row it wrote');
        $this->assertSame($before + 1, AuditLog::query()->count(), 'T-AUD-01 exactly one row was added');

        $stored = AuditLog::query()->orderByDesc('id')->first();

        $this->assertSame(AuditRecorder::CREATED, (string) $stored->event, 'T-AUD-01 the event is stored');
        $this->assertSame($user->id, (int) $stored->user_id, 'T-AUD-01 the actor is stored');
        $this->assertSame($customer::class, (string) $stored->subject_type, 'T-AUD-01 the subject type is stored');
        $this->assertSame($customer->getKey(), (int) $stored->subject_id, 'T-AUD-01 the subject id is stored');
        $this->assertSame('ایجاد پروندهٔ مشتری', (string) $stored->description, 'T-AUD-01 the description survives Persian text');

        $this->assertIsArray($stored->changes, 'T-AUD-01 the change set is stored as an array');
        $this->assertSame('سارا احمدی', $stored->changes['display_name'] ?? null, 'T-AUD-01 and keeps the value');
    }

    /* T-AUD-02 */
    private function assertEveryEventKindIsAccepted(): void
    {
        /* The five kinds §10 names explicitly: create, edit, delete, reveal a
         * password, export confidential data. If one of these were misspelled in
         * the constant, the audit page would silently show nothing for that kind
         * and no test would notice — the constants are the vocabulary. */
        $kinds = [
            AuditRecorder::CREATED,
            AuditRecorder::UPDATED,
            AuditRecorder::DELETED,
            AuditRecorder::REVEALED,
            AuditRecorder::EXPORTED,
        ];

        $this->assertCount(5, array_unique($kinds), 'T-AUD-02 the five kinds are distinct strings');

        foreach ($kinds as $kind) {
            $row = AuditRecorder::record($kind, null, 'آزمون ' . $kind);
            $this->assertNotNull($row, 'T-AUD-02 the recorder accepts event "' . $kind . '"');
        }

        $stored = AuditLog::query()
            ->whereIn('event', $kinds)
            ->pluck('event')
            ->unique()
            ->values()
            ->all();

        $this->assertCount(5, $stored, 'T-AUD-02 all five kinds are queryable afterwards');

        foreach ($kinds as $kind) {
            $this->assertTrue(in_array($kind, $stored, true), 'T-AUD-02 "' . $kind . '" is in the table');
        }
    }

    /* T-AUD-03 */
    private function assertASecretInAChangeSetIsNeverStored(): void
    {
        $secret = 'Hunter2-Real-Password';

        $row = AuditRecorder::record(
            AuditRecorder::UPDATED,
            null,
            'تغییر رمز',
            [
                'name' => 'سارا',
                'password' => $secret,
                'password_confirmation' => $secret,
                'nested' => ['api_key' => $secret, 'label' => 'کلید اصلی'],
            ]
        );

        $this->assertNotNull($row, 'T-AUD-03 the event is still recorded');

        /* Read back from the table, not from the object: the assertion is about
         * what a support engineer would find in the database. */
        $stored = AuditLog::query()->orderByDesc('id')->first();
        $serialised = json_encode($stored->changes, JSON_UNESCAPED_UNICODE);

        $this->assertNotContains($secret, (string) $serialised, 'T-AUD-03 the password is nowhere in the stored row');
        $this->assertSame('[redacted]', $stored->changes['password'] ?? null, 'T-AUD-03 the password field is masked');
        $this->assertSame('[redacted]', $stored->changes['password_confirmation'] ?? null, 'T-AUD-03 and its confirmation');
        $this->assertSame('[redacted]', $stored->changes['nested']['api_key'] ?? null, 'T-AUD-03 and a nested secret');

        /* The non-secret fields must SURVIVE. A redactor that dropped everything
         * would pass the assertions above and destroy the audit trail's value. */
        $this->assertSame('سارا', $stored->changes['name'] ?? null, 'T-AUD-03 the harmless field is kept');
        $this->assertSame('کلید اصلی', $stored->changes['nested']['label'] ?? null, 'T-AUD-03 and a harmless sibling');
    }

    /* T-AUD-04 — the SCRUBBER's real contract, both directions.
     *
     * THE FIRST VERSION OF THIS TEST WAS WRONG, and the correction is the point.
     * It asserted that a prose description («… رمز خود را تغییر داد به Zx9-…»)
     * would have its trailing value masked. Run against the code, it failed —
     * correctly. `scrub()` deliberately masks only the `key: value` and
     * `key = value` forms, with a comment recording why: the first draft masked
     * any word after the keyword and turned «password changed for user 4» into
     * «password [redacted] for user 4», destroying the information the audit page
     * exists to show while making the control LOOK stronger.
     *
     * So the test now asserts what the control actually promises, in both
     * directions. The second direction is the one that matters and the one a
     * one-sided test would have lost: prose must survive intact. A scrubber that
     * masked every following word would pass a "the secret is gone" assertion and
     * be unusable.
     */
    private function assertASecretInADescriptionIsScrubbedNotDropped(): void
    {
        $secret = 'Zx9-Plaintext-Secret';

        /* (a) the form that IS masked: an explicit assignment. */
        $row = AuditRecorder::record(
            AuditRecorder::UPDATED,
            null,
            'password=' . $secret . ' for user 4'
        );

        $this->assertNotNull($row, 'T-AUD-04 an assigned secret is recorded');

        $stored = AuditLog::query()->orderByDesc('id')->first();
        $description = (string) $stored->description;

        $this->assertNotContains($secret, $description, 'T-AUD-04 an assigned secret is masked out of the description');
        $this->assertContains('password=', $description, 'T-AUD-04 the keyword is kept so the event stays readable');
        $this->assertContains('for user 4', $description, 'T-AUD-04 and the rest of the sentence survives');

        /* (b) an application ciphertext with no keyword in front of it. */
        $v2 = AuditRecorder::record(AuditRecorder::REVEALED, null, 'ciphertext v1:QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo=');
        $this->assertNotNull($v2, 'T-AUD-04 an envelope-shaped value is recorded');

        $stored2 = AuditLog::query()->orderByDesc('id')->first();
        $this->assertNotContains('QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo', (string) $stored2->description,
            'T-AUD-04 an envelope ciphertext is masked even with no keyword before it');

        /* (c) prose must NOT be mangled — the failure mode a one-sided test loses. */
        $prose = 'کاربر رمز خود را تغییر داد به‌صورت عادی برای کاربر ۴';
        $v3 = AuditRecorder::record(AuditRecorder::UPDATED, null, $prose);
        $this->assertNotNull($v3, 'T-AUD-04 prose is recorded');

        $stored3 = AuditLog::query()->orderByDesc('id')->first();
        $this->assertSame($prose, (string) $stored3->description,
            'T-AUD-04 ordinary Persian prose is stored verbatim, not over-masked');

        /* (d) and the scrubber is actually CALLED. This is the assertion that would
         * have caught the original defect: scrub() existed, was unit-tested, and
         * AuditRecorder never invoked it. */
        $sources = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Security/AuditRecorder.php');
        $this->assertContains('AuditLog::scrub(', $sources,
            'T-AUD-04 the recorder calls the scrubber — a written-but-unreachable redactor is not a control');
    }

    /* T-AUD-05 */
    private function assertAFailedWriteDoesNotBreakTheCaller(): void
    {
        /* The recorder promises that a full/broken audit table never stops a user
         * saving a payslip. Prove it by removing the table underneath it. */
        $this->harness->connection->statement('DROP TABLE audit_logs');

        $threw = null;
        $returned = 'not-called';

        try {
            $returned = AuditRecorder::record(AuditRecorder::CREATED, null, 'پس از حذف جدول');
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertNull($threw, 'T-AUD-05 a broken audit table does not throw into the caller');
        $this->assertNull($returned, 'T-AUD-05 and the recorder reports failure by returning null');

        /* Recreate the table directly rather than re-running migrate(): migrate()
         * is not idempotent and would fail on the first table that survived. */
        $this->harness->connection->statement(
            'CREATE TABLE audit_logs ('
            . 'id integer primary key autoincrement, '
            . 'user_id integer null, event varchar not null, '
            . 'subject_type varchar null, subject_id integer null, '
            . 'description varchar null, changes text null, '
            . 'ip varchar null, user_agent varchar null, created_at datetime null)'
        );

        $row = AuditRecorder::record(AuditRecorder::CREATED, null, 'بعد از ترمیم');
        $this->assertNotNull($row, 'T-AUD-05 and it works again once the table exists');
    }
}
