<?php

namespace App\Services\Pdf;

use RuntimeException;

/**
 * Derives the open password for a confidential PDF.
 *
 * THE RULE (docs/PDF_SECURITY_POLICY.md §3.2)
 * -------------------------------------------
 * PDF only supports a TEXT password — binary passwords have no portable
 * representation in the format. The key is 32 random bytes, which is not
 * something anybody types. So the password is derived from the key rather than
 * being the key:
 *
 *     password = base32(HMAC-SHA256(key, "pdf:v1:<docType>:<subjectId>"))[0:20]
 *
 * WHY DERIVED AND NOT STORED
 * --------------------------
 * Three properties fall out of deriving instead of storing, and all three were
 * the reason for choosing it:
 *
 *  1. NO PASSWORD TABLE. There is nothing to back up, nothing to leak, and
 *     nothing to lose. The password for any document that exists can be
 *     recomputed by whoever holds the key.
 *
 *  2. PER-DOCUMENT PASSWORDS. Because the subject id is in the HMAC message, a
 *     password that leaks opens exactly one document — not every document in
 *     the project. A shared password would make every export a copy of the same
 *     secret.
 *
 *  3. TYPE SEPARATION. `<docType>` is in the message too, so the password for a
 *     payslip cannot open a contract even when both belong to the same person.
 *
 * Guessability is the HMAC's job: without the key nobody can compute the
 * password from a document id, so the id being visible in a URL or a filename
 * reveals nothing.
 *
 * VERSIONING: `v1` is in the message on purpose. Changing the derivation later
 * (a longer password, a different KDF) means bumping to `v2` without
 * invalidating every PDF already issued — they keep verifying under `v1`.
 *
 * WHY base32 AND NOT base64
 * -------------------------
 * The password is read from a screen and typed by a person. base32's alphabet
 * (A–Z, 2–7) has no case sensitivity and no characters that look alike in a
 * Persian-friendly font — no `0`/`O`, no `1`/`l`/`I`, no `+`/`/`. The grouping
 * dashes are presentation only and are stripped before use.
 */
final class PdfPassword
{
    /** The derivation version. Bump only alongside a compatibility path. */
    public const VERSION = 'v1';

    /** Characters of the derived secret used in the password. */
    private const LENGTH = 20;

    /** Presentation grouping, e.g. AAAA-BBBB-CCCC-DDDD-EEEE. */
    private const GROUP = 4;

    /**
     * @param  string|null  $key  base64-encoded 32 bytes, or null when unset
     */
    public function __construct(private readonly ?string $key)
    {
    }

    /**
     * True when a usable key is configured.
     *
     * Callers must refuse to build a confidential PDF when this is false —
     * emitting one without a password is the failure mode the policy forbids.
     */
    public function isConfigured(): bool
    {
        return self::decodeKey($this->key) !== null;
    }

    /**
     * The password for one document, with the readable grouping.
     */
    public function for(string $docType, int|string $subjectId): string
    {
        return self::group($this->raw($docType, $subjectId));
    }

    /**
     * The password without grouping — what is actually fed to the PDF library.
     *
     * Kept separate from for() so a caller that needs the exact bytes does not
     * have to strip dashes and risk forgetting.
     */
    public function raw(string $docType, int|string $subjectId): string
    {
        $key = self::decodeKey($this->key);

        if ($key === null) {
            // Not a validation error the caller can retry: without a key there
            // is no password, and a confidential PDF without one must not exist.
            throw new PdfProtectedException(
                'کلید رمزگذاری PDF تنظیم نشده است. صدور سند محرمانه بدون رمز مجاز نیست.'
            );
        }

        $message = self::VERSION . ':' . $docType . ':' . (string) $subjectId;

        $digest = hash_hmac('sha256', $message, $key, true);

        return substr(self::base32($digest), 0, self::LENGTH);
    }

    /**
     * Decode and validate the key.
     *
     * A wrong-length key is treated as no key. Accepting a short key would
     * silently weaken every password derived from it, and the operator would
     * have no way to notice.
     */
    private static function decodeKey(?string $key): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }

        $decoded = base64_decode(trim($key), true);

        if ($decoded === false || strlen($decoded) !== 32) {
            return null;
        }

        return $decoded;
    }

    private static function base32(string $bytes): string
    {
        static $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            // The final chunk is padded to 5 bits with zeros rather than
            // dropped — base32 without padding is still unambiguous for our
            // fixed-length prefix, and dropping would waste entropy.
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= $alphabet[bindec($chunk)];
        }

        return $out;
    }

    private static function group(string $raw): string
    {
        return implode('-', str_split($raw, self::GROUP));
    }

    /**
     * Generate a fresh key, base64-encoded. Used by `vira:pdf-key`.
     */
    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }
}
