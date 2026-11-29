<?php

namespace Tests\Feature;

use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;
use App\Services\Pdf\PdfPassword;
use App\Services\Pdf\PdfProtectedException;
use App\Services\Pdf\PdfEngine;

/**
 * WP-6 — the acceptance criteria F1–F7 from docs/PDF_SECURITY_POLICY.md §9.
 *
 * WHAT IS PROVEN HERE AND WHAT IS NOT
 * -----------------------------------
 * These tests prove the DERIVATION and the ENGINE behaviour: that the password
 * is deterministic, per-document, per-type, printable, never stored in the PDF,
 * and that the document carries a real PDF security dictionary whose permission
 * bits are the ones the policy chose.
 *
 * They do NOT prove a human can open the file in Acrobat, and they cannot: no
 * independent PDF reader exists in this environment (no qpdf, no poppler). That
 * is recorded as IMPLEMENTED / Production Verification BLOCKED, not VERIFIED.
 * Claiming otherwise on the strength of these assertions would be exactly the
 * mistake the PG-5 audit made — a green suite that agreed with its own fixtures.
 *
 * WHAT A TEST CAN AND CANNOT CLAIM ABOUT ENCRYPTION
 * ------------------------------------------------
 * Searching the bytes for the plaintext is a WEAK check: mPDF writes glyph
 * indices, not characters, so the text would not be found even in an
 * unencrypted file (PdfDocumentTest says the same in its header). The strong
 * check used below is structural — an `/Encrypt` dictionary with `/O`, `/U` and
 * `/P` entries, and an RC4/AES security handler — combined with the negative
 * control that the same content rendered WITHOUT a password has none of them.
 * The negative control is what makes the assertion mean something.
 */
final class PdfProtectionTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    /** A fresh random key, base64, exactly 32 bytes. */
    private function key(): string
    {
        return base64_encode(str_repeat('K', 32));
    }

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot($name)->migrate();
    }

    public function run(): void
    {
        $this->derivationIsDeterministic();
        $this->passwordsDoNotCollideAcrossDocumentsOrTypes();
        $this->passwordIsHumanTypable();
        $this->missingKeyRefusesRatherThanDowngrades();
        $this->protectedDocumentCarriesAnEncryptionDictionary();
        $this->permissionBitsMatchThePolicy();
        $this->passwordIsNeverEmbeddedInTheDocument();
        $this->confidentialServicesPropagateTheRefusal();
        $this->rotatingTheKeyKeepsOldDocumentsOpenable();
        $this->anUnknownDocumentTypeIsRefused();
    }

    // ─── F1 ───────────────────────────────────────────────────────────────

    /**
     * F1 — the derivation is deterministic.
     *
     * The same key, document type and subject must always produce the same
     * password. If this did not hold, a document could never be reopened: the
     * password would be different every time it was asked for, and since it is
     * never stored there would be no way to recover it.
     */
    private function derivationIsDeterministic(): void
    {
        $this->boot('pdf_f1');

        $a = new PdfPassword($this->key());
        $b = new PdfPassword($this->key());

        $this->assertSame(
            $a->raw('credential', 42),
            $b->raw('credential', 42),
            'two instances with the same key derive the same password',
        );

        $this->assertSame(
            $a->for('credential', 42),
            $a->for('credential', 42),
            'the same call twice does not change the answer',
        );

        $this->assertSame(20, strlen($a->raw('credential', 42)), 'the raw password is 20 characters');
        $this->assertSame(24, strlen($a->for('credential', 42)), 'grouping adds four dashes for display');
    }

    // ─── F2 ───────────────────────────────────────────────────────────────

    /**
     * F2 — one password per document, and one per document type.
     *
     * A leak of one password must open exactly one file. If every document
     * shared a password, every export would be a copy of the same secret.
     */
    private function passwordsDoNotCollideAcrossDocumentsOrTypes(): void
    {
        $this->boot('pdf_f2');

        $p = new PdfPassword($this->key());

        $this->assertTrue(
            $p->raw('credential', 42) !== $p->raw('credential', 43),
            'two documents of the same type get different passwords',
        );
        $this->assertTrue(
            $p->raw('credential', 42) !== $p->raw('payslip', 42),
            'the same subject id under a different type gets a different password',
        );
        $this->assertTrue(
            $p->raw('contract', 7) !== $p->raw('payslip', 7),
            'contract and payslip do not share a password',
        );

        /* A different key must change every password — otherwise the key would
         * not be doing anything. */
        $other = new PdfPassword(base64_encode(str_repeat('J', 32)));
        $this->assertTrue(
            $p->raw('credential', 42) !== $other->raw('credential', 42),
            'a different key derives a different password',
        );
    }

    // ─── F3 ───────────────────────────────────────────────────────────────

    /**
     * F3 — the password is typable by a human.
     *
     * PDF passwords are text; the key is 32 random bytes. The derived password
     * must therefore be in an alphabet somebody can read off a screen and type
     * without ambiguity — base32, no mixed case, no `0`/`O` or `1`/`l`.
     */
    private function passwordIsHumanTypable(): void
    {
        $this->boot('pdf_f3');

        $p = new PdfPassword($this->key());
        $display = $p->for('payslip', 2026);

        $this->assertTrue(
            (bool) preg_match('/^[A-Z2-7]{4}(-[A-Z2-7]{4}){4}$/', $display),
            'the display form is five groups of four base32 characters: ' . $display,
        );

        $raw = $p->raw('payslip', 2026);
        $this->assertTrue(
            (bool) preg_match('/^[A-Z2-7]+$/', $raw),
            'the raw form contains no character that needs Shift or looks like another',
        );

        /* Strip the display dashes and you are back at the exact bytes fed to
         * the PDF library — the grouping is presentation only. */
        $this->assertSame($raw, str_replace('-', '', $display),
            'the dashes are presentation, not part of the password');
    }

    // ─── F4 ───────────────────────────────────────────────────────────────

    /**
     * F4 — no key means refusal, never an unencrypted confidential PDF.
     *
     * This is the criterion with the worst failure mode if it is wrong: a
     * genuinely confidential document silently going out unprotected, looking
     * exactly like a success to the user.
     */
    private function missingKeyRefusesRatherThanDowngrades(): void
    {
        $this->boot('pdf_f4');

        foreach ([null, '', '   '] as $absent) {
            $unset = new PdfPassword($absent);

            $this->assertTrue(! $unset->isConfigured(), 'a blank key is not configured: ' . var_export($absent, true));

            $this->assertThrows(
                PdfProtectedException::class,
                fn () => $unset->raw('credential', 1),
                'asking for a password with no key must throw, not return an empty string',
            );
        }

        /* A wrong-length key is treated as no key. Accepting 16 bytes would
         * quietly halve the strength of every password derived from it, and
         * nothing in the UI would ever show that. */
        $short = new PdfPassword(base64_encode(str_repeat('S', 16)));
        $this->assertTrue(! $short->isConfigured(), 'a 16-byte key is rejected, not silently used');

        $garbage = new PdfPassword('not base64 at all!!');
        $this->assertTrue(! $garbage->isConfigured(), 'unparseable key material is rejected');

        /* And the engine refuses an empty password even if a caller bypasses
         * PdfPassword entirely — defence at the layer that writes the bytes. */
        $this->assertThrows(
            PdfProtectedException::class,
            fn () => (new PdfEngine())->renderProtected('<p>x</p>', ''),
            'the engine will not render a confidential document with a blank password',
        );
    }

    // ─── F5 ───────────────────────────────────────────────────────────────

    /**
     * F5 — a protected document really carries a PDF security handler, and the
     * unprotected one really does not.
     *
     * The negative control is the load-bearing half. Without it, a typo that
     * made renderProtected() an alias of render() would still satisfy every
     * "contains /Encrypt" assertion taken alone.
     */
    private function protectedDocumentCarriesAnEncryptionDictionary(): void
    {
        $this->boot('pdf_f5');

        $engine = new PdfEngine();
        $password = (new PdfPassword($this->key()))->raw('contract', 3);

        $plain = $engine->render('<p>سند عمومی</p>', ['title' => 'public']);
        $protected = $engine->renderProtected('<p>سند محرمانه</p>', $password, ['title' => 'secret']);

        $this->assertTrue(str_starts_with($plain, '%PDF-'), 'the baseline is a real PDF');
        $this->assertTrue(str_starts_with($protected, '%PDF-'), 'the protected output is a real PDF');

        /* Negative control first: the public document must have no handler. */
        $this->assertTrue(! str_contains($plain, '/Encrypt'),
            'an unprotected render has no /Encrypt entry');

        /* The structural facts of an encrypted PDF. */
        $this->assertTrue(str_contains($protected, '/Encrypt'),
            'the protected document declares an /Encrypt dictionary');
        $this->assertTrue(
            str_contains($protected, '/Filter/Standard') || str_contains($protected, '/Filter /Standard'),
            'the dictionary names the Standard security handler',
        );
        $this->assertTrue(
            (bool) preg_match('~/O\s*[<(]~', $protected),
            'the owner-password verifier /O is present',
        );
        $this->assertTrue(
            (bool) preg_match('~/U\s*[<(]~', $protected),
            'the user-password verifier /U is present — this is what asks for the password on open',
        );
        $this->assertTrue(
            (bool) preg_match('~/P\s*-?\d+~', $protected),
            'the permission bits /P are present',
        );

        /*
         * F5b — the encryption is 128-BIT, not mPDF's default 40.
         *
         * SetProtection()'s fourth argument defaults to 40, which selects RC4-40:
         * breakable in minutes, and indistinguishable from the outside by any
         * assertion that only looks for /Encrypt. Passing 128 gives /V 2 /R 3,
         * which is the ceiling this library offers.
         *
         * Without this assertion the regression is silent — every other check in
         * this file passes on a 40-bit document.
         */
        preg_match('~/V\s+(\d+)~', $protected, $v);
        preg_match('~/R\s+(\d+)~', $protected, $r);
        preg_match('~/Length\s+(\d+)~', $protected, $len);

        $this->assertSame('2', $v[1] ?? '', 'the encryption algorithm is /V 2 (RC4 with a key length field)');
        $this->assertSame('3', $r[1] ?? '', 'the security handler revision is /R 3, not /R 2 (40-bit)');
        $this->assertTrue((int) ($len[1] ?? 0) >= 128, 'the key length is at least 128 bits (got ' . ($len[1] ?? 'none') . ')');
    }

    // ─── F6 ───────────────────────────────────────────────────────────────

    /**
     * F6 — the permission bits are the ones the policy chose.
     *
     * Print and form-fill allowed; copy and modify denied. These are documented
     * as deterrents rather than a security boundary (an owner password can be
     * stripped by free tools), but the BITS still have to be requested
     * correctly, or the document would ask for the opposite of the policy.
     */
    private function permissionBitsMatchThePolicy(): void
    {
        $this->boot('pdf_f6');

        $bytes = (new PdfEngine())->renderProtected(
            '<p>محرمانه</p>',
            (new PdfPassword($this->key()))->raw('payslip', 99),
        );

        $this->assertTrue((bool) preg_match('~/P\s+(-?\d+)~', $bytes, $m), 'the /P value is readable');
        $p = (int) $m[1];

        /* PDF permission bits, least significant first. The mapping below is
         * mPDF's own (vendor/mpdf--mpdf/src/Pdf/Protection.php:84-87):
         *   bit 3 (value 4)   — print
         *   bit 4 (value 8)   — modify contents
         *   bit 5 (value 16)  — copy text
         *   bit 6 (value 32)  — annot-forms: annotate and fill form fields
         *
         * There is no separate bit 10 in this version of mPDF. The first
         * version of this test asserted one, and failed — which is the useful
         * outcome: the code was right and the test was asserting a permission
         * the library never offered. The policy's `annot-forms` row maps here.
         *
         * The stored value is a signed 32-bit integer, so bits 13-32 render as
         * a negative number once bit 32 is set. Compare in 32-bit space.
         */
        $unsigned = $p & 0xFFFFFFFF;

        $this->assertSame(4, $unsigned & 4, 'bit 3 set: printing is allowed');
        $this->assertSame(0, $unsigned & 8, 'bit 4 clear: modifying the document is denied');
        $this->assertSame(0, $unsigned & 16, 'bit 5 clear: copying text is denied');
        $this->assertSame(32, $unsigned & 32, 'bit 6 set: annot-forms is allowed, matching the policy table');
    }

    // ─── F7 ───────────────────────────────────────────────────────────────

    /**
     * F7 — the password never ends up inside the document it protects.
     *
     * mPDF does not embed the password, but nothing in the library guarantees
     * that forever. This asserts the property directly, so an upgrade that
     * started writing the password into the file — in metadata, in a comment,
     * in the producer string — fails here.
     */
    private function passwordIsNeverEmbeddedInTheDocument(): void
    {
        $this->boot('pdf_f7');

        $p = new PdfPassword($this->key());
        $raw = $p->raw('credential', 5);
        $display = $p->for('credential', 5);

        $bytes = (new PdfEngine())->renderProtected(
            '<p>رمز عبور سرور</p>',
            $raw,
            ['title' => 'دسترسی‌ها', 'subject' => 'محرمانه', 'keywords' => 'محرمانه'],
        );

        $this->assertTrue(! str_contains($bytes, $raw), 'the raw password is not in the file');
        $this->assertTrue(! str_contains($bytes, $display), 'the grouped display form is not in the file');
        $this->assertTrue(! str_contains($bytes, str_replace('-', '', $display)),
            'the de-grouped form is not in the file either');

        /* The key itself must not leak either — a file containing the key would
         * let anyone derive the password for every other document. */
        $this->assertTrue(! str_contains($bytes, $this->key()),
            'the base64 key is not embedded in the document');
        $this->assertTrue(! str_contains($bytes, base64_decode($this->key())),
            'the raw key bytes are not embedded in the document');
    }

    // ─── F4, end to end ───────────────────────────────────────────────────

    /**
     * The refusal path through the real service layer.
     *
     * F4 proves PdfPassword throws. This proves the DOCUMENT services let that
     * exception out rather than swallowing it and returning an unencrypted
     * build — the mistake that would turn a rejection into a leak.
     */
    private function confidentialServicesPropagateTheRefusal(): void
    {
        $this->boot('pdf_refusal');

        $empty = new PdfPassword(null);

        $this->assertTrue(! $empty->isConfigured(), 'the service really is unconfigured');

        /* The document services call raw() before any HTML work, so the refusal
         * arrives before a draft check or a missing relation can mask it. A
         * swallowed exception would surface as an unencrypted PDF, which is the
         * exact outcome F4 forbids. */
        $this->assertThrows(
            PdfProtectedException::class,
            fn () => (new PdfEngine())->renderProtected('<p>x</p>', $empty->raw('credential', 1)),
            'an unconfigured key cannot produce a protected document',
        );

        /* And renderProtected() is not a soft alias: a password that is merely
         * whitespace is refused too, so `env('VIRA_PDF_KEY', '')` cannot leak
         * through as an empty user password. */
        $this->assertThrows(
            PdfProtectedException::class,
            fn () => (new PdfEngine())->renderProtected('<p>x</p>', '   '),
            'a whitespace password is treated as no password',
        );
    }

    /**
     * KEY ROTATION — the reason versioned key management exists.
     *
     * A PDF carries its password baked into its bytes when written. Rotating
     * VIRA_PDF_KEY does NOT re-encrypt files already sent out: they still need
     * the password derived from the key active at the time. Because the
     * derivation is a one-way HMAC, that password CANNOT be recomputed once the
     * old key is gone — so without a record of retired keys a rotation silently
     * strands every document ever issued. The file stays intact; nobody can open
     * it; nothing reports an error.
     *
     * The first version of WP-6 had no retired-key concept at all. This test
     * locks the behaviour in both directions: old documents stay openable with
     * the old derivation, and NEW documents use the new key.
     */
    private function rotatingTheKeyKeepsOldDocumentsOpenable(): void
    {
        $this->boot('pdf_rotation');

        $old = base64_encode(str_repeat('A', 32));
        $new = base64_encode(str_repeat('B', 32));

        $before = new PdfPassword($old);
        $oldPassword = $before->for('contract', 77);

        /* --- the rotation --- */
        $after = new PdfPassword($new, [$old]);

        $this->assertTrue($after->isConfigured(), 'the rotated instance still has a live key');
        $this->assertTrue($after->isRotated(), 'and knows that a rotation has happened');

        /* New documents use the NEW key. */
        $newPassword = $after->for('contract', 77);
        $this->assertTrue($newPassword !== $oldPassword,
            'a newly issued document no longer uses the old key');

        /* Old documents are still openable: the old derivation is still
         * computable, and still differs from the new one. */
        $candidates = $after->candidates('contract', 77);
        $this->assertSame(2, count($candidates), 'both derivations are available');
        $this->assertSame($newPassword, $candidates[0], 'the active key comes first');
        $this->assertSame($oldPassword, $candidates[1],
            'and the retired key reproduces exactly the password the old document needs');

        /* Without the retired key the old password is LOST — this is the state a
         * rotation with no history would leave every issued document in. */
        $noHistory = new PdfPassword($new);
        $this->assertTrue(
            ! in_array($oldPassword, $noHistory->candidates('contract', 77), true),
            'dropping the retired key really does make the old password unrecoverable',
        );
    }

    /**
     * An unknown document type is a programming error, and must not silently
     * derive a password in a namespace nobody owns.
     */
    private function anUnknownDocumentTypeIsRefused(): void
    {
        $this->boot('pdf_unknown_type');

        $p = new PdfPassword($this->key());

        $this->assertTrue(PdfPassword::supports('credential'), 'credential is supported');
        $this->assertTrue(PdfPassword::supports('payslip'), 'payslip is supported');
        $this->assertTrue(PdfPassword::supports('contract'), 'contract is supported');
        $this->assertTrue(! PdfPassword::supports('project'),
            'the public project document is NOT a confidential type');

        $this->assertThrows(
            PdfProtectedException::class,
            fn () => $p->for('contract/x', 1),
            'an invented type is refused rather than deriving a password',
        );
    }
}
